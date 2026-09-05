<?php
declare(strict_types=1);

/**
 * Caption: sumber tunggal konfigurasi OAuth Google Drive untuk backup Job.
 * Scope drive.file membatasi akses hanya pada file yang dibuat/dibuka oleh aplikasi.
 */
final class BcmGoogleDriveOAuth
{
    public const REDIRECT_URI = 'https://job.barokahcncmadura.my.id/gdrive-callback.php';
    public const GOOGLE_SCOPE = 'https://www.googleapis.com/auth/drive.file';
    public const RCLONE_SCOPE = 'drive.file';
}
