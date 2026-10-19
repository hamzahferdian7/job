(function attachItemRowReorder(root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmItemRowReorder = api;
})(typeof window !== 'undefined' ? window : globalThis, function createItemRowReorder() {
  'use strict';

  /** Caption: satu operasi memindahkan objek ukuran utuh agar harga, bentuk, dan catatan tidak terpisah. */
  function moveItem(items, fromIndex, toIndex) {
    if (!Array.isArray(items)) return { moved: false, fromIndex, toIndex };
    const from = Number(fromIndex);
    const to = Number(toIndex);
    const valid = Number.isInteger(from) && Number.isInteger(to)
      && from >= 0 && to >= 0 && from < items.length && to < items.length;
    if (!valid || from === to) return { moved: false, fromIndex: from, toIndex: to };
    const [item] = items.splice(from, 1);
    items.splice(to, 0, item);
    return { moved: true, fromIndex: from, toIndex: to, item };
  }

  /** Caption: posisi penunjuk diterjemahkan ke nomor baris yang benar-benar berada di bawah pegangan. */
  function targetIndexAtY(tbody, clientY, fallbackIndex) {
    const rows = [...tbody.querySelectorAll('tr[data-item-index]')];
    if (!rows.length) return fallbackIndex;
    const firstRect = rows[0].getBoundingClientRect();
    const lastRect = rows[rows.length - 1].getBoundingClientRect();
    if (clientY < firstRect.top) return Number(rows[0].dataset.itemIndex);
    if (clientY >= lastRect.bottom) return Number(rows[rows.length - 1].dataset.itemIndex);
    for (const row of rows) {
      const rect = row.getBoundingClientRect();
      if (clientY >= rect.top && clientY < rect.bottom) return Number(row.dataset.itemIndex);
    }
    return rows.reduce((nearest, row) => {
      const rect = row.getBoundingClientRect();
      const distance = Math.abs(clientY - (rect.top + (rect.height / 2)));
      return distance < nearest.distance
        ? { distance, index: Number(row.dataset.itemIndex) }
        : nearest;
    }, { distance: Infinity, index: fallbackIndex }).index;
  }

  /** Caption: kelas asal dan tujuan memberi umpan balik tanpa mengubah data sebelum pengguna melepas pegangan. */
  function paintDragState(tbody, state) {
    tbody.querySelectorAll('.item-row-reorder-source,.item-row-reorder-target').forEach(row => {
      row.classList.remove('item-row-reorder-source', 'item-row-reorder-target');
    });
    const source = tbody.querySelector(`tr[data-item-index="${state.fromIndex}"]`);
    const target = tbody.querySelector(`tr[data-item-index="${state.targetIndex}"]`);
    source?.classList.add('item-row-reorder-source');
    if (target && target !== source) target.classList.add('item-row-reorder-target');
  }

  /** Caption: controller memakai event delegasi agar tetap aktif setelah isi tabel dirender ulang. */
  function init(options) {
    const tbody = options?.tbody;
    if (!tbody) return null;
    tbody._itemRowReorderOptions = options;
    if (tbody._itemRowReorderController) return tbody._itemRowReorderController;

    let dragState = null;
    let autoScrollFrame = 0;
    let suppressClickUntil = 0;

    const currentOptions = () => tbody._itemRowReorderOptions || options;

    /** Caption: fokus dikembalikan ke nomor baru supaya operator keyboard tidak kehilangan posisi. */
    function moveAndRender(fromIndex, toIndex, inputMethod) {
      const config = currentOptions();
      config.beforeMove?.();
      const result = moveItem(config.getItems?.(), fromIndex, toIndex);
      if (!result.moved) return false;
      config.render?.();
      config.onMove?.({ ...result, inputMethod });
      requestAnimationFrame(() => {
        const movedHandle = tbody.querySelector(`[data-row-reorder-handle][data-item-index="${toIndex}"]`);
        movedHandle?.focus({ preventScroll: true });
      });
      return true;
    }

    /** Caption: modal bergulir otomatis saat pegangan mendekati tepi agar baris jauh tetap terjangkau. */
    function runAutoScroll() {
      cancelAnimationFrame(autoScrollFrame);
      const tick = () => {
        if (!dragState) return;
        const scrollArea = dragState.scrollArea;
        if (dragState.dragged && scrollArea) {
          const rect = scrollArea.getBoundingClientRect();
          const edge = Math.min(72, Math.max(44, rect.height * 0.16));
          let delta = 0;
          if (dragState.clientY < rect.top + edge) delta = -10;
          else if (dragState.clientY > rect.bottom - edge) delta = 10;
          if (delta) {
            scrollArea.scrollTop += delta;
            dragState.targetIndex = targetIndexAtY(tbody, dragState.clientY, dragState.targetIndex);
            paintDragState(tbody, dragState);
          }
        }
        autoScrollFrame = requestAnimationFrame(tick);
      };
      autoScrollFrame = requestAnimationFrame(tick);
    }

    /** Caption: pembersihan selalu melepas pointer dan kelas agar pembatalan sentuhan tidak meninggalkan tabel terkunci. */
    function clearDrag() {
      cancelAnimationFrame(autoScrollFrame);
      autoScrollFrame = 0;
      tbody.classList.remove('item-row-reorder-active');
      tbody.querySelectorAll('.item-row-reorder-source,.item-row-reorder-target').forEach(row => {
        row.classList.remove('item-row-reorder-source', 'item-row-reorder-target');
      });
      document.body.classList.remove('item-row-reorder-page-lock');
      dragState = null;
    }

    tbody.addEventListener('pointerdown', event => {
      const handle = event.target.closest('[data-row-reorder-handle]');
      if (!handle || event.isPrimary === false || (event.pointerType === 'mouse' && event.button !== 0)) return;
      const row = handle.closest('tr[data-item-index]');
      if (!row) return;
      currentOptions().beforeStart?.();
      event.preventDefault();
      handle.setPointerCapture?.(event.pointerId);
      const itemIndex = Number(row.dataset.itemIndex);
      dragState = {
        pointerId: event.pointerId,
        handle,
        fromIndex: itemIndex,
        targetIndex: itemIndex,
        startY: event.clientY,
        clientY: event.clientY,
        dragged: false,
        scrollArea: handle.closest('.modal-body') || tbody.parentElement,
      };
      tbody.classList.add('item-row-reorder-active');
      document.body.classList.add('item-row-reorder-page-lock');
      paintDragState(tbody, dragState);
      runAutoScroll();
    });

    tbody.addEventListener('pointermove', event => {
      if (!dragState || dragState.pointerId !== event.pointerId) return;
      event.preventDefault();
      dragState.clientY = event.clientY;
      if (Math.abs(event.clientY - dragState.startY) > 4) dragState.dragged = true;
      dragState.targetIndex = targetIndexAtY(tbody, event.clientY, dragState.targetIndex);
      paintDragState(tbody, dragState);
    });

    tbody.addEventListener('pointerup', event => {
      if (!dragState || dragState.pointerId !== event.pointerId) return;
      const { fromIndex, targetIndex, dragged, handle, pointerId } = dragState;
      if (handle.hasPointerCapture?.(pointerId)) handle.releasePointerCapture(pointerId);
      clearDrag();
      if (dragged) {
        suppressClickUntil = Date.now() + 400;
        moveAndRender(fromIndex, targetIndex, event.pointerType === 'touch' ? 'touch' : 'pointer');
      }
    });

    tbody.addEventListener('pointercancel', clearDrag);
    tbody.addEventListener('lostpointercapture', () => {
      if (dragState) clearDrag();
    });

    /** Caption: klik atau tap nomor membuka jalur langsung untuk mengetik nomor tujuan. */
    tbody.addEventListener('click', event => {
      const handle = event.target.closest('[data-row-reorder-handle]');
      if (!handle) return;
      event.preventDefault();
      if (Date.now() < suppressClickUntil) return;
      const config = currentOptions();
      const fromIndex = Number(handle.dataset.itemIndex);
      const items = config.getItems?.() || [];
      config.requestDestination?.({
        fromIndex,
        count: items.length,
        move: toIndex => moveAndRender(fromIndex, toIndex, 'direct'),
      });
    });

    tbody.addEventListener('keydown', event => {
      const handle = event.target.closest('[data-row-reorder-handle]');
      if (!handle) return;
      const items = currentOptions().getItems?.() || [];
      const fromIndex = Number(handle.dataset.itemIndex);
      let toIndex = fromIndex;
      if (event.key === 'ArrowUp') toIndex = Math.max(0, fromIndex - 1);
      else if (event.key === 'ArrowDown') toIndex = Math.min(items.length - 1, fromIndex + 1);
      else if (event.key === 'Home') toIndex = 0;
      else if (event.key === 'End') toIndex = Math.max(0, items.length - 1);
      else return;
      event.preventDefault();
      moveAndRender(fromIndex, toIndex, 'keyboard');
    });

    const controller = { moveItem: moveAndRender, cancel: clearDrag };
    tbody._itemRowReorderController = controller;
    return controller;
  }

  return { init, moveItem, targetIndexAtY };
});
