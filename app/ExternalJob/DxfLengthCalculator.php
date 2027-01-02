<?php

declare(strict_types=1);

namespace App\ExternalJob;

use Generator;
use RuntimeException;

/**
 * Caption: kalkulator membaca pasangan kode DXF secara streaming supaya file besar
 * tidak digandakan menjadi jutaan array PHP dan menghabiskan worker Dashboard.
 */
final class DxfLengthCalculator
{
    private float $lengthUnits = 0.0;
    private string $entityType = '';
    private array $entityValues = [];
    private ?array $lwCurrent = null;
    private ?array $lwFirst = null;
    private ?array $lwPrevious = null;
    private bool $lwClosed = false;
    private ?array $classicPolyline = null;

    public static function calculateCm(string $path): float
    {
        return self::measure($path)['raw_cm'];
    }

    private int $pierces = 0;
    private ?array $lastEnd = null;

    /** Satu titik tembus menambah 2 mm. Pembulatan dilakukan sesudah panjang dijumlahkan. */
    public static function measure(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return ['raw_cm'=>0.0, 'pierces'=>0, 'billable_cm'=>0.0];
        }

        $calculator = new self();
        foreach (self::pairs($path) as [$code, $value]) {
            $calculator->accept($code, $value);
        }
        $calculator->finishEntity();
        $calculator->closeClassicPolyline();

        // Caption: Dashboard dan viewer memakai milimeter, sedangkan harga Helmi
        // disimpan per sentimeter seperti perilaku parser lama.
        return [
            'raw_cm'=>round($calculator->lengthUnits / 10, 2),
            'pierces'=>$calculator->pierces,
            'billable_cm'=>round(($calculator->lengthUnits + 2 * $calculator->pierces) / 10, 2),
        ];
    }

    /** @return Generator<int, array{0:string,1:string}> */
    private static function pairs(string $path): Generator
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('File DXF tidak dapat dibuka');
        }

        try {
            while (($codeLine = fgets($handle)) !== false) {
                $valueLine = fgets($handle);
                if ($valueLine === false) {
                    break;
                }
                yield [trim($codeLine), trim($valueLine)];
            }
        } finally {
            fclose($handle);
        }
    }

    private function accept(string $code, string $value): void
    {
        if ($code === '0') {
            $this->finishEntity();
            $this->startEntity(strtoupper($value));
            return;
        }

        if ($this->entityType === 'LWPOLYLINE') {
            $this->acceptLwPolylineValue($code, $value);
            return;
        }

        if ($this->entityType === 'POLYLINE' && $code === '70') {
            if ($this->classicPolyline !== null) {
                $this->classicPolyline['closed'] = (((int)$value & 1) === 1);
            }
            return;
        }

        if ($this->entityType === 'VERTEX') {
            if (in_array($code, ['10', '20', '42'], true)) {
                $this->entityValues[$code] = $value;
            }
            return;
        }

        $acceptedCodes = match ($this->entityType) {
            'LINE' => ['10', '20', '11', '21'],
            'CIRCLE' => ['40'],
            'ARC' => ['40', '50', '51'],
            default => [],
        };
        if (in_array($code, $acceptedCodes, true) && !array_key_exists($code, $this->entityValues)) {
            $this->entityValues[$code] = $value;
        }
    }

    private function startEntity(string $type): void
    {
        if ($this->classicPolyline !== null && !in_array($type, ['VERTEX', 'SEQEND'], true)) {
            $this->closeClassicPolyline();
        }

        $this->entityType = $type;
        $this->entityValues = [];

        if ($type === 'POLYLINE') {
            $this->classicPolyline = [
                'closed' => false,
                'first' => null,
                'previous' => null,
            ];
        } elseif ($type === 'LWPOLYLINE') {
            $this->lwCurrent = null;
            $this->lwFirst = null;
            $this->lwPrevious = null;
            $this->lwClosed = false;
        } elseif ($type === 'SEQEND') {
            $this->closeClassicPolyline();
        }
    }

    private function finishEntity(): void
    {
        if ($this->entityType === '') {
            return;
        }

        // Ikuti toleransi sambungan LINE di Mitra. Satu polyline hanya menembus sekali.
        if (in_array($this->entityType, ['POLYLINE','LWPOLYLINE'], true)
            || (in_array($this->entityType, ['ARC','CIRCLE'], true) && self::number($this->entityValues['40'] ?? 0) > 0)) {
            $this->pierces++;
            $this->lastEnd = null;
        }
        if ($this->entityType === 'LINE') {
            $required = ['10', '20', '11', '21'];
            if (count(array_intersect($required, array_keys($this->entityValues))) === count($required)) {
                $x = self::number($this->entityValues['10']);
                $y = self::number($this->entityValues['20']);
                $end = [self::number($this->entityValues['11']), self::number($this->entityValues['21'])];
                if ($end === [$x, $y]) return;
                if (!$this->lastEnd || abs($x-$this->lastEnd[0]) > 0.01 || abs($y-$this->lastEnd[1]) > 0.01) {
                    $this->pierces++;
                }
                $this->lastEnd = $end;
                $this->lengthUnits += hypot(
                    self::number($this->entityValues['11']) - self::number($this->entityValues['10']),
                    self::number($this->entityValues['21']) - self::number($this->entityValues['20'])
                );
            }
        } elseif ($this->entityType === 'CIRCLE') {
            $radius = self::number($this->entityValues['40'] ?? 0);
            if ($radius > 0) {
                $this->lengthUnits += 2 * M_PI * $radius;
            }
        } elseif ($this->entityType === 'ARC') {
            $radius = self::number($this->entityValues['40'] ?? 0);
            if ($radius > 0) {
                $start = self::number($this->entityValues['50'] ?? 0);
                $end = self::number($this->entityValues['51'] ?? 0);
                $delta = fmod($end - $start, 360.0);
                if ($delta < 0) {
                    $delta += 360.0;
                }
                $this->lengthUnits += $radius * deg2rad($delta ?: 360.0);
            }
        } elseif ($this->entityType === 'LWPOLYLINE') {
            $this->appendLwCurrent();
            if ($this->lwClosed && $this->lwPrevious !== null && $this->lwFirst !== null) {
                $this->lengthUnits += self::segmentLength($this->lwPrevious, $this->lwFirst);
            }
            $this->lwCurrent = null;
            $this->lwFirst = null;
            $this->lwPrevious = null;
            $this->lwClosed = false;
        } elseif ($this->entityType === 'VERTEX') {
            $this->appendClassicVertex();
        }

        $this->entityType = '';
        $this->entityValues = [];
    }

    private function acceptLwPolylineValue(string $code, string $value): void
    {
        if ($code === '70') {
            $this->lwClosed = (((int)$value & 1) === 1);
            return;
        }
        if ($code === '10') {
            $this->appendLwCurrent();
            $this->lwCurrent = ['x' => self::number($value), 'y' => 0.0, 'bulge' => 0.0];
        } elseif ($code === '20' && $this->lwCurrent !== null) {
            $this->lwCurrent['y'] = self::number($value);
        } elseif ($code === '42' && $this->lwCurrent !== null) {
            $this->lwCurrent['bulge'] = self::number($value);
        }
    }

    private function appendLwCurrent(): void
    {
        if ($this->lwCurrent === null) {
            return;
        }
        if ($this->lwFirst === null) {
            $this->lwFirst = $this->lwCurrent;
        }
        if ($this->lwPrevious !== null) {
            $this->lengthUnits += self::segmentLength($this->lwPrevious, $this->lwCurrent);
        }
        $this->lwPrevious = $this->lwCurrent;
        $this->lwCurrent = null;
    }

    private function appendClassicVertex(): void
    {
        if ($this->classicPolyline === null || !isset($this->entityValues['10'], $this->entityValues['20'])) {
            return;
        }
        $vertex = [
            'x' => self::number($this->entityValues['10']),
            'y' => self::number($this->entityValues['20']),
            'bulge' => self::number($this->entityValues['42'] ?? 0),
        ];
        if ($this->classicPolyline['first'] === null) {
            $this->classicPolyline['first'] = $vertex;
        }
        if ($this->classicPolyline['previous'] !== null) {
            $this->lengthUnits += self::segmentLength($this->classicPolyline['previous'], $vertex);
        }
        $this->classicPolyline['previous'] = $vertex;
    }

    private function closeClassicPolyline(): void
    {
        if ($this->classicPolyline === null) {
            return;
        }
        if ($this->classicPolyline['closed']
            && $this->classicPolyline['previous'] !== null
            && $this->classicPolyline['first'] !== null) {
            $this->lengthUnits += self::segmentLength(
                $this->classicPolyline['previous'],
                $this->classicPolyline['first']
            );
        }
        $this->classicPolyline = null;
    }

    private static function segmentLength(array $from, array $to): float
    {
        $chord = hypot(($to['x'] ?? 0) - ($from['x'] ?? 0), ($to['y'] ?? 0) - ($from['y'] ?? 0));
        $bulge = (float)($from['bulge'] ?? 0);
        if ($chord <= 0) {
            return 0.0;
        }
        if (abs($bulge) < 1e-9) {
            return $chord;
        }
        $theta = 4 * atan(abs($bulge));
        $radius = $chord / (2 * sin($theta / 2));
        return abs($radius * $theta);
    }

    private static function number(mixed $value): float
    {
        return (float)str_replace(',', '.', (string)$value);
    }
}
