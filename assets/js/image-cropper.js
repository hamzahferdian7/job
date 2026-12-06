(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.ImageCropper = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  const OVERLAY_ALPHA = 0.7;
  const MIN_SELECTION = 0.08;
  const INITIAL_INSET = 0.04;
  const MAX_OUTPUT_EDGE = 4096;
  const MAX_OUTPUT_PIXELS = 20_000_000;
  const MIN_TEXT_SIZE = 0.035;
  const DEFAULT_TEXT_SIZE = 0.09;
  const MAX_TEXT_SIZE = 0.28;
  const MAX_TEXT_LENGTH = 80;

  function clamp(value, minimum, maximum) {
    return Math.min(maximum, Math.max(minimum, value));
  }

  /** Caption geometri: batas minimum mencegah crop terseret menjadi garis yang tidak dapat disimpan. */
  function normalizeSelection(selection, minimumWidth = MIN_SELECTION, minimumHeight = MIN_SELECTION) {
    const width = clamp(Number(selection?.width) || 0, minimumWidth, 1);
    const height = clamp(Number(selection?.height) || 0, minimumHeight, 1);
    return {
      x: clamp(Number(selection?.x) || 0, 0, 1 - width),
      y: clamp(Number(selection?.y) || 0, 0, 1 - height),
      width,
      height,
    };
  }

  /** Caption ekspor: koordinat normal menjaga hasil crop sama pada layar kecil maupun desktop. */
  function selectionToPixels(selection, sourceWidth, sourceHeight) {
    const safe = normalizeSelection(selection, 1 / sourceWidth, 1 / sourceHeight);
    const x = clamp(Math.floor(safe.x * sourceWidth), 0, sourceWidth - 1);
    const y = clamp(Math.floor(safe.y * sourceHeight), 0, sourceHeight - 1);
    const right = clamp(Math.ceil((safe.x + safe.width) * sourceWidth), x + 1, sourceWidth);
    const bottom = clamp(Math.ceil((safe.y + safe.height) * sourceHeight), y + 1, sourceHeight);
    return { x, y, width: right - x, height: bottom - y };
  }

  function isFullSelection(selection) {
    const tolerance = 0.0005;
    return selection.x <= tolerance
      && selection.y <= tolerance
      && selection.x + selection.width >= 1 - tolerance
      && selection.y + selection.height >= 1 - tolerance;
  }

  /** Caption teks: ukuran dan posisi dinormalisasi agar hasil simpan sama pada HP maupun desktop. */
  function normalizeTextOverlay(overlay) {
    const text = String(overlay?.text || '').trim().slice(0, MAX_TEXT_LENGTH);
    if (!text) return null;
    return {
      text,
      x: clamp(Number(overlay?.x) || 0, 0, 1),
      y: clamp(Number(overlay?.y) || 0, 0, 1),
      size: clamp(Number(overlay?.size) || DEFAULT_TEXT_SIZE, MIN_TEXT_SIZE, MAX_TEXT_SIZE),
    };
  }

  function outputType(file) {
    const type = String(file?.type || '').toLowerCase();
    if (type === 'image/png') return { mime: 'image/png', extension: 'png', quality: undefined };
    if (type === 'image/webp') return { mime: 'image/webp', extension: 'webp', quality: 0.94 };
    return { mime: 'image/jpeg', extension: 'jpg', quality: 0.94 };
  }

  function croppedFilename(file, extension) {
    const original = String(file?.name || 'referensi').replace(/\.[^.]+$/, '');
    const stem = original.replace(/[^a-z0-9._-]+/gi, '-').replace(/^-+|-+$/g, '') || 'referensi';
    return `${stem}-crop.${extension}`;
  }

  function canvasBlob(canvas, type, quality) {
    return new Promise((resolve, reject) => {
      canvas.toBlob(blob => {
        if (blob) resolve(blob);
        else reject(new Error('Browser tidak dapat membuat hasil crop.'));
      }, type, quality);
    });
  }

  /** Caption teks: outline gelap menjaga tulisan putih tetap terbaca di foto terang maupun gelap. */
  function drawText(context, overlay, x, y, fontSize, maxWidth) {
    const safe = normalizeTextOverlay(overlay);
    if (!safe) return null;
    const availableWidth = Math.max(40, maxWidth);
    let fittedSize = Math.max(8, fontSize);
    context.save();
    context.font = `700 ${fittedSize}px system-ui, sans-serif`;
    const initialWidth = context.measureText(safe.text).width;
    if (initialWidth > availableWidth) {
      fittedSize = Math.max(8, fittedSize * (availableWidth / initialWidth));
      context.font = `700 ${fittedSize}px system-ui, sans-serif`;
    }
    const metrics = context.measureText(safe.text);
    const width = Math.min(metrics.width, availableWidth);
    const ascent = metrics.actualBoundingBoxAscent || fittedSize * 0.78;
    const descent = metrics.actualBoundingBoxDescent || fittedSize * 0.22;
    const padding = Math.max(5, fittedSize * 0.16);
    const bounds = {
      x: x - (width / 2) - padding,
      y: y - ascent - padding,
      width: width + (padding * 2),
      height: ascent + descent + (padding * 2),
    };
    context.textAlign = 'center';
    context.textBaseline = 'alphabetic';
    context.lineJoin = 'round';
    context.strokeStyle = 'rgba(2, 6, 23, .9)';
    context.lineWidth = Math.max(2, fittedSize * 0.11);
    context.strokeText(safe.text, x, y, availableWidth);
    context.fillStyle = '#ffffff';
    context.fillText(safe.text, x, y, availableWidth);
    context.restore();
    return bounds;
  }

  /** Caption pilihan: garis putus menandai teks aktif tanpa menutup isi foto. */
  function drawTextSelection(context, bounds) {
    if (!bounds) return;
    context.save();
    context.setLineDash([6, 4]);
    context.strokeStyle = '#22d3ee';
    context.lineWidth = 2;
    context.strokeRect(bounds.x, bounds.y, bounds.width, bounds.height);
    context.restore();
  }

  /** Caption kualitas: sisi hasil dibatasi 4096 px agar foto besar tidak menghabiskan memori ponsel. */
  async function createCroppedFile(file, image, selection, textOverlay = null) {
    const safeText = normalizeTextOverlay(textOverlay);
    if (isFullSelection(selection) && !safeText) return file;
    const source = selectionToPixels(selection, image.naturalWidth, image.naturalHeight);
    const outputScale = Math.min(
      1,
      MAX_OUTPUT_EDGE / source.width,
      MAX_OUTPUT_EDGE / source.height,
      Math.sqrt(MAX_OUTPUT_PIXELS / (source.width * source.height)),
    );
    const outputWidth = Math.max(1, Math.round(source.width * outputScale));
    const outputHeight = Math.max(1, Math.round(source.height * outputScale));
    const canvas = document.createElement('canvas');
    canvas.width = outputWidth;
    canvas.height = outputHeight;
    const context = canvas.getContext('2d', { alpha: true });
    if (!context) throw new Error('Browser tidak dapat menyiapkan kanvas crop.');
    context.imageSmoothingEnabled = true;
    context.imageSmoothingQuality = 'high';
    const format = outputType(file);
    if (format.mime === 'image/jpeg') {
      context.fillStyle = '#ffffff';
      context.fillRect(0, 0, outputWidth, outputHeight);
    }
    context.drawImage(
      image,
      source.x,
      source.y,
      source.width,
      source.height,
      0,
      0,
      outputWidth,
      outputHeight,
    );
    if (safeText) {
      const textX = ((safeText.x * image.naturalWidth) - source.x) * outputScale;
      const textBaseline = ((safeText.y * image.naturalHeight) - source.y) * outputScale;
      drawText(
        context,
        safeText,
        textX,
        textBaseline,
        safeText.size * image.naturalHeight * outputScale,
        outputWidth * 0.9,
      );
    }
    const blob = await canvasBlob(canvas, format.mime, format.quality);
    return new File([blob], croppedFilename(file, format.extension), {
      type: format.mime,
      lastModified: Date.now(),
    });
  }

  function imageFromFile(file) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file);
      const image = new Image();
      image.onload = () => resolve({ image, url });
      image.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error('Gambar tidak dapat dibuka untuk crop.'));
      };
      image.src = url;
    });
  }

  function dialogMarkup() {
    return `
      <form class="image-cropper-card" method="dialog">
        <header class="image-cropper-head">
          <div>
            <h2 id="imageCropperTitle">Crop gambar referensi</h2>
            <p id="imageCropperFilename"></p>
          </div>
          <button class="image-cropper-close" type="button" aria-label="Batal dan tutup editor">Tutup</button>
        </header>
        <div class="image-cropper-body">
          <p class="image-cropper-instruction">Area terang akan disimpan. Area gelap 70% akan dibuang.</p>
          <div class="image-cropper-text-tools">
            <label for="imageCropperText">Teks pada gambar</label>
            <div class="image-cropper-text-entry">
              <input id="imageCropperText" class="image-cropper-text-input" type="text" maxlength="${MAX_TEXT_LENGTH}" autocomplete="off" placeholder="Ketik teks">
              <button class="image-cropper-text-add" type="button">Tambah teks</button>
            </div>
            <div class="image-cropper-text-settings" hidden>
              <label for="imageCropperTextSize">Ukuran teks <output class="image-cropper-text-size-output" for="imageCropperTextSize"></output></label>
              <input id="imageCropperTextSize" class="image-cropper-text-size" type="range" min="${MIN_TEXT_SIZE * 100}" max="${MAX_TEXT_SIZE * 100}" step="0.5" value="${DEFAULT_TEXT_SIZE * 100}">
              <button class="image-cropper-text-delete" type="button">Hapus teks</button>
            </div>
          </div>
          <div class="image-cropper-stage" aria-busy="true">
            <canvas class="image-cropper-canvas" tabindex="0" aria-label="Editor crop dan teks. Tarik sudut crop untuk mengubah ukuran, tarik area terang untuk memindahkan, atau tarik teks untuk menggesernya."></canvas>
          </div>
          <p class="image-cropper-help">Tarik sudut atau area terang untuk crop. Tarik teks untuk memindahkan. Di HP, cubit teks untuk mengubah ukuran.</p>
          <p class="image-cropper-status" role="status" aria-live="polite">Membuka gambar...</p>
        </div>
        <footer class="image-cropper-foot">
          <button class="image-cropper-reset" type="button">Pakai gambar penuh</button>
          <span class="image-cropper-foot-spacer"></span>
          <button class="image-cropper-cancel" type="button">Batal</button>
          <button class="image-cropper-save" type="button" disabled>Simpan crop</button>
        </footer>
      </form>`;
  }

  /** Caption editor: lapisan gelap digambar empat sisi agar area simpan tidak kehilangan kecerahan asli. */
  function open(file, options = {}) {
    return new Promise(resolve => {
      if (typeof document === 'undefined' || typeof Image === 'undefined') {
        resolve(null);
        return;
      }

      const previousFocus = document.activeElement;
      const dialog = document.createElement('dialog');
      dialog.className = 'image-cropper-dialog';
      dialog.setAttribute('aria-labelledby', 'imageCropperTitle');
      dialog.innerHTML = dialogMarkup();
      document.body.appendChild(dialog);
      document.documentElement.classList.add('image-cropper-open');

      const title = dialog.querySelector('#imageCropperTitle');
      const filename = dialog.querySelector('#imageCropperFilename');
      const stage = dialog.querySelector('.image-cropper-stage');
      const canvas = dialog.querySelector('.image-cropper-canvas');
      const status = dialog.querySelector('.image-cropper-status');
      const closeButton = dialog.querySelector('.image-cropper-close');
      const cancelButton = dialog.querySelector('.image-cropper-cancel');
      const resetButton = dialog.querySelector('.image-cropper-reset');
      const saveButton = dialog.querySelector('.image-cropper-save');
      const textInput = dialog.querySelector('.image-cropper-text-input');
      const textAddButton = dialog.querySelector('.image-cropper-text-add');
      const textSettings = dialog.querySelector('.image-cropper-text-settings');
      const textSize = dialog.querySelector('.image-cropper-text-size');
      const textSizeOutput = dialog.querySelector('.image-cropper-text-size-output');
      const textDeleteButton = dialog.querySelector('.image-cropper-text-delete');
      title.textContent = String(options.title || 'Crop gambar referensi');
      filename.textContent = String(file?.name || 'Gambar referensi');

      let loadedImage = null;
      let objectUrl = '';
      let finished = false;
      let busy = false;
      let frame = { width: 1, height: 1 };
      let selection = normalizeSelection({
        x: INITIAL_INSET,
        y: INITIAL_INSET,
        width: 1 - (INITIAL_INSET * 2),
        height: 1 - (INITIAL_INSET * 2),
      });
      let textOverlay = null;
      let textBounds = null;
      let activeTarget = 'crop';
      let drag = null;
      let pinch = null;
      const activePointers = new Map();
      let resizeObserver = null;

      const finish = result => {
        if (finished) return;
        finished = true;
        resizeObserver?.disconnect();
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        try { if (dialog.open) dialog.close(); } catch (_) {}
        dialog.remove();
        document.documentElement.classList.toggle(
          'image-cropper-open',
          Boolean(document.querySelector('.image-cropper-dialog')),
        );
        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
        resolve(result);
      };

      const cropBounds = () => ({
        x: selection.x * frame.width,
        y: selection.y * frame.height,
        width: selection.width * frame.width,
        height: selection.height * frame.height,
      });

      const clampTextToSelection = () => {
        if (!textOverlay) return;
        textOverlay.x = clamp(textOverlay.x, selection.x, selection.x + selection.width);
        textOverlay.y = clamp(textOverlay.y, selection.y, selection.y + selection.height);
      };

      const syncTextControls = () => {
        textSettings.hidden = !textOverlay;
        textAddButton.textContent = textOverlay ? 'Perbarui teks' : 'Tambah teks';
        if (!textOverlay) return;
        textSize.value = String(textOverlay.size * 100);
        textSizeOutput.value = `${Math.max(8, Math.round(textOverlay.size * frame.height))} px`;
        textDeleteButton.disabled = false;
      };

      const updateStatus = () => {
        if (!loadedImage || busy) return;
        const pixels = selectionToPixels(selection, loadedImage.naturalWidth, loadedImage.naturalHeight);
        const textStatus = normalizeTextOverlay(textOverlay) ? ', teks ikut disimpan' : '';
        status.textContent = `Area disimpan: ${pixels.width} × ${pixels.height} px${textStatus}`;
      };

      const draw = () => {
        if (!loadedImage) return;
        const availableWidth = Math.max(240, Math.min(stage.clientWidth || 960, 1200));
        const availableHeight = Math.max(220, Math.min(window.innerHeight * 0.58, 720));
        const scale = Math.min(
          availableWidth / loadedImage.naturalWidth,
          availableHeight / loadedImage.naturalHeight,
        );
        frame.width = Math.max(1, Math.round(loadedImage.naturalWidth * scale));
        frame.height = Math.max(1, Math.round(loadedImage.naturalHeight * scale));
        const pixelRatio = Math.min(window.devicePixelRatio || 1, 2);
        canvas.style.width = `${frame.width}px`;
        canvas.style.height = `${frame.height}px`;
        canvas.width = Math.max(1, Math.round(frame.width * pixelRatio));
        canvas.height = Math.max(1, Math.round(frame.height * pixelRatio));
        const context = canvas.getContext('2d');
        context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);
        context.clearRect(0, 0, frame.width, frame.height);
        context.drawImage(loadedImage, 0, 0, frame.width, frame.height);

        const crop = cropBounds();
        textBounds = textOverlay
          ? drawText(
            context,
            textOverlay,
            textOverlay.x * frame.width,
            textOverlay.y * frame.height,
            textOverlay.size * frame.height,
            crop.width * 0.9,
          )
          : null;
        context.fillStyle = `rgba(0, 0, 0, ${OVERLAY_ALPHA})`;
        context.fillRect(0, 0, frame.width, crop.y);
        context.fillRect(0, crop.y + crop.height, frame.width, frame.height - crop.y - crop.height);
        context.fillRect(0, crop.y, crop.x, crop.height);
        context.fillRect(crop.x + crop.width, crop.y, frame.width - crop.x - crop.width, crop.height);
        context.strokeStyle = '#22d3ee';
        context.lineWidth = 2;
        context.strokeRect(crop.x + 1, crop.y + 1, Math.max(0, crop.width - 2), Math.max(0, crop.height - 2));

        const handles = [
          [crop.x, crop.y],
          [crop.x + crop.width, crop.y],
          [crop.x + crop.width, crop.y + crop.height],
          [crop.x, crop.y + crop.height],
        ];
        for (const [x, y] of handles) {
          context.beginPath();
          context.arc(x, y, 8, 0, Math.PI * 2);
          context.fillStyle = '#ffffff';
          context.fill();
          context.strokeStyle = '#0891b2';
          context.lineWidth = 3;
          context.stroke();
        }
        if (activeTarget === 'text') drawTextSelection(context, textBounds);
        syncTextControls();
        updateStatus();
      };

      const eventPoint = event => {
        const bounds = canvas.getBoundingClientRect();
        return {
          x: clamp(event.clientX - bounds.left, 0, bounds.width),
          y: clamp(event.clientY - bounds.top, 0, bounds.height),
        };
      };

      const hitText = point => Boolean(textBounds
        && point.x >= textBounds.x - 12
        && point.x <= textBounds.x + textBounds.width + 12
        && point.y >= textBounds.y - 12
        && point.y <= textBounds.y + textBounds.height + 12);

      const hitAction = point => {
        const crop = cropBounds();
        const handles = {
          nw: [crop.x, crop.y],
          ne: [crop.x + crop.width, crop.y],
          se: [crop.x + crop.width, crop.y + crop.height],
          sw: [crop.x, crop.y + crop.height],
        };
        for (const [name, [x, y]] of Object.entries(handles)) {
          if (Math.hypot(point.x - x, point.y - y) <= 28) return name;
        }
        if (point.x >= crop.x && point.x <= crop.x + crop.width
          && point.y >= crop.y && point.y <= crop.y + crop.height) return 'move';
        return Object.entries(handles).sort((left, right) => {
          const leftDistance = Math.hypot(point.x - left[1][0], point.y - left[1][1]);
          const rightDistance = Math.hypot(point.x - right[1][0], point.y - right[1][1]);
          return leftDistance - rightDistance;
        })[0][0];
      };

      const applyDrag = point => {
        if (!drag) return;
        const deltaX = (point.x - drag.point.x) / frame.width;
        const deltaY = (point.y - drag.point.y) / frame.height;
        if (drag.action === 'text' && textOverlay) {
          textOverlay.x = drag.textOverlay.x + deltaX;
          textOverlay.y = drag.textOverlay.y + deltaY;
          clampTextToSelection();
          draw();
          return;
        }
        const start = drag.selection;
        if (drag.action === 'move') {
          selection = normalizeSelection({
            ...start,
            x: start.x + deltaX,
            y: start.y + deltaY,
          });
        } else {
          let left = start.x;
          let top = start.y;
          let right = start.x + start.width;
          let bottom = start.y + start.height;
          if (drag.action.includes('w')) left = clamp(start.x + deltaX, 0, right - MIN_SELECTION);
          if (drag.action.includes('e')) right = clamp(start.x + start.width + deltaX, left + MIN_SELECTION, 1);
          if (drag.action.includes('n')) top = clamp(start.y + deltaY, 0, bottom - MIN_SELECTION);
          if (drag.action.includes('s')) bottom = clamp(start.y + start.height + deltaY, top + MIN_SELECTION, 1);
          selection = normalizeSelection({ x: left, y: top, width: right - left, height: bottom - top });
        }
        clampTextToSelection();
        draw();
      };

      canvas.addEventListener('pointerdown', event => {
        if (!loadedImage || busy) return;
        const point = eventPoint(event);
        activePointers.set(event.pointerId, point);
        if (event.pointerType === 'touch' && activePointers.size === 2
          && textOverlay && activeTarget === 'text') {
          const [first, second] = Array.from(activePointers.values());
          pinch = {
            distance: Math.max(1, Math.hypot(second.x - first.x, second.y - first.y)),
            center: { x: (first.x + second.x) / 2, y: (first.y + second.y) / 2 },
            textOverlay: { ...textOverlay },
          };
          drag = null;
        } else if (hitText(point)) {
          activeTarget = 'text';
          drag = {
            pointerId: event.pointerId,
            action: 'text',
            point,
            textOverlay: { ...textOverlay },
          };
        } else {
          activeTarget = 'crop';
          drag = {
            pointerId: event.pointerId,
            action: hitAction(point),
            point,
            selection: { ...selection },
          };
        }
        draw();
        canvas.setPointerCapture?.(event.pointerId);
        event.preventDefault();
      });
      canvas.addEventListener('pointermove', event => {
        if (!activePointers.has(event.pointerId)) return;
        const point = eventPoint(event);
        activePointers.set(event.pointerId, point);
        if (pinch && activePointers.size >= 2 && textOverlay) {
          const [first, second] = Array.from(activePointers.values());
          const distance = Math.max(1, Math.hypot(second.x - first.x, second.y - first.y));
          const center = { x: (first.x + second.x) / 2, y: (first.y + second.y) / 2 };
          textOverlay.size = clamp(
            pinch.textOverlay.size * (distance / pinch.distance),
            MIN_TEXT_SIZE,
            MAX_TEXT_SIZE,
          );
          textOverlay.x = pinch.textOverlay.x + ((center.x - pinch.center.x) / frame.width);
          textOverlay.y = pinch.textOverlay.y + ((center.y - pinch.center.y) / frame.height);
          clampTextToSelection();
          draw();
        } else if (drag?.pointerId === event.pointerId) {
          applyDrag(point);
        }
        event.preventDefault();
      });
      const stopDrag = event => {
        activePointers.delete(event.pointerId);
        if (pinch) {
          pinch = null;
          drag = null;
        } else if (drag?.pointerId === event.pointerId) {
          drag = null;
        }
        try { canvas.releasePointerCapture?.(event.pointerId); } catch (_) {}
      };
      canvas.addEventListener('pointerup', stopDrag);
      canvas.addEventListener('pointercancel', stopDrag);

      canvas.addEventListener('keydown', event => {
        if (!loadedImage || busy || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        const step = event.ctrlKey ? 0.02 : 0.006;
        if (activeTarget === 'text' && textOverlay) {
          if (event.shiftKey) {
            const grows = event.key === 'ArrowRight' || event.key === 'ArrowUp';
            textOverlay.size = clamp(
              textOverlay.size + (grows ? 0.005 : -0.005),
              MIN_TEXT_SIZE,
              MAX_TEXT_SIZE,
            );
          } else {
            textOverlay.x += event.key === 'ArrowLeft' ? -step : (event.key === 'ArrowRight' ? step : 0);
            textOverlay.y += event.key === 'ArrowUp' ? -step : (event.key === 'ArrowDown' ? step : 0);
            clampTextToSelection();
          }
          draw();
          return;
        }
        if (event.shiftKey) {
          const next = { ...selection };
          if (event.key === 'ArrowLeft') next.width -= step;
          if (event.key === 'ArrowRight') next.width += step;
          if (event.key === 'ArrowUp') next.height -= step;
          if (event.key === 'ArrowDown') next.height += step;
          selection = normalizeSelection(next);
        } else {
          const deltaX = event.key === 'ArrowLeft' ? -step : (event.key === 'ArrowRight' ? step : 0);
          const deltaY = event.key === 'ArrowUp' ? -step : (event.key === 'ArrowDown' ? step : 0);
          selection = normalizeSelection({ ...selection, x: selection.x + deltaX, y: selection.y + deltaY });
        }
        clampTextToSelection();
        draw();
      });

      /** Caption kontrol teks: satu objek dapat diperbarui tanpa menumpuk teks yang tidak sengaja. */
      const applyTextInput = () => {
        const text = String(textInput.value || '').trim().slice(0, MAX_TEXT_LENGTH);
        if (!text) {
          status.textContent = 'Ketik teks yang ingin ditambahkan.';
          textInput.focus();
          return;
        }
        if (textOverlay) {
          textOverlay.text = text;
        } else {
          textOverlay = {
            text,
            x: selection.x + (selection.width / 2),
            y: selection.y + (selection.height / 2),
            size: DEFAULT_TEXT_SIZE,
          };
        }
        activeTarget = 'text';
        draw();
      };
      textAddButton.addEventListener('click', applyTextInput);
      textInput.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        applyTextInput();
      });
      textInput.addEventListener('input', () => {
        if (!textOverlay) return;
        textOverlay.text = String(textInput.value || '').slice(0, MAX_TEXT_LENGTH);
        draw();
      });
      textSize.addEventListener('input', () => {
        if (!textOverlay) return;
        textOverlay.size = clamp(Number(textSize.value) / 100, MIN_TEXT_SIZE, MAX_TEXT_SIZE);
        activeTarget = 'text';
        draw();
      });
      textDeleteButton.addEventListener('click', () => {
        textOverlay = null;
        textBounds = null;
        activeTarget = 'crop';
        textInput.value = '';
        syncTextControls();
        draw();
        textInput.focus();
      });

      const cancel = () => { if (!busy) finish(null); };
      closeButton.addEventListener('click', cancel);
      cancelButton.addEventListener('click', cancel);
      dialog.addEventListener('cancel', event => {
        event.preventDefault();
        cancel();
      });
      resetButton.addEventListener('click', () => {
        if (!loadedImage || busy) return;
        selection = { x: 0, y: 0, width: 1, height: 1 };
        draw();
        canvas.focus();
      });
      saveButton.addEventListener('click', async () => {
        if (!loadedImage || busy) return;
        busy = true;
        for (const control of [
          saveButton,
          resetButton,
          cancelButton,
          closeButton,
          textInput,
          textAddButton,
          textSize,
          textDeleteButton,
        ]) control.disabled = true;
        status.textContent = 'Menyiapkan hasil crop...';
        try {
          finish(await createCroppedFile(file, loadedImage, selection, textOverlay));
        } catch (error) {
          busy = false;
          for (const control of [
            saveButton,
            resetButton,
            cancelButton,
            closeButton,
            textInput,
            textAddButton,
            textSize,
            textDeleteButton,
          ]) control.disabled = false;
          status.textContent = error?.message || 'Hasil crop gagal dibuat. Coba lagi.';
        }
      });

      try {
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
      } catch (_) {
        dialog.setAttribute('open', '');
      }

      imageFromFile(file).then(result => {
        if (finished) {
          URL.revokeObjectURL(result.url);
          return;
        }
        loadedImage = result.image;
        objectUrl = result.url;
        stage.setAttribute('aria-busy', 'false');
        saveButton.disabled = false;
        draw();
        canvas.focus();
        resizeObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(draw) : null;
        resizeObserver?.observe(stage);
      }).catch(error => {
        stage.setAttribute('aria-busy', 'false');
        status.textContent = error?.message || 'Gambar tidak dapat dibuka untuk crop.';
      });
    });
  }

  /** Caption batch: semua pilihan diselesaikan dulu agar batal crop tidak mengunggah separuh daftar. */
  async function cropFiles(files, options = {}) {
    const sourceFiles = Array.from(files || []);
    const cropped = [];
    for (let index = 0; index < sourceFiles.length; index++) {
      const countLabel = sourceFiles.length > 1 ? ` (${index + 1}/${sourceFiles.length})` : '';
      const result = await open(sourceFiles[index], {
        ...options,
        title: `${options.title || 'Crop gambar referensi'}${countLabel}`,
      });
      if (!result) return null;
      cropped.push(result);
    }
    return cropped;
  }

  return Object.freeze({
    OVERLAY_ALPHA,
    MIN_SELECTION,
    MIN_TEXT_SIZE,
    MAX_TEXT_SIZE,
    normalizeSelection,
    normalizeTextOverlay,
    selectionToPixels,
    createCroppedFile,
    open,
    cropFiles,
  });
});
