import { requestJson, setMessage, setPill } from './robot-ui';
import { fromRect, handlePoints, hitTestBox, hitTestHandle, moveBox, resizeBoxByHandle, toRect } from './label-geometry';

const page = document.querySelector('[data-dataset-labeler-page]');
const dashboard = window.robotDashboard;

if (page && dashboard?.urls?.datasetLabels) {
    const CLASS_COLORS = [
        '#10b981', // plastic_bottle
        '#06b6d4', // other_plastic
        '#8b5cf6', // plastic_wrapper
        '#f59e0b', // paper
        '#3b82f6', // metal_can
        '#f43f5e', // aluminum_can
    ];
    const HANDLE_CURSORS = {
        nw: 'nwse-resize',
        se: 'nwse-resize',
        ne: 'nesw-resize',
        sw: 'nesw-resize',
        n: 'ns-resize',
        s: 'ns-resize',
        e: 'ew-resize',
        w: 'ew-resize',
    };

    const canvas = document.getElementById('labelerCanvas');
    const ctx = canvas.getContext('2d');
    const emptyState = document.getElementById('labelerEmptyState');
    const categorySelect = document.getElementById('labelerCategoryFilter');
    const statusButtons = [...page.querySelectorAll('[data-labeler-status]')];
    const autoSuggestToggle = document.getElementById('labelerAutoSuggestToggle');
    const classButtons = [...page.querySelectorAll('[data-labeler-class]')];
    const boxList = document.getElementById('labelerBoxList');
    const boxCountEl = document.getElementById('labelerBoxCount');
    const progressBadge = document.getElementById('labelerProgressBadge');
    const backgroundBadge = document.getElementById('labelerBackgroundBadge');
    const progressBar = document.getElementById('labelerProgressBar');
    const counterEl = document.getElementById('labelerCounter');
    const filenameEl = document.getElementById('labelerFilename');
    const itemStatusBadge = document.getElementById('labelerItemStatus');
    const messageEl = document.getElementById('labelerMessage');

    const prevBtn = document.getElementById('labelerPrevButton');
    const nextBtn = document.getElementById('labelerNextButton');
    const suggestBtn = document.getElementById('labelerSuggestButton');
    const clearBtn = document.getElementById('labelerClearButton');
    const saveNextBtn = document.getElementById('labelerSaveNextButton');
    const deletePhotoBtn = document.getElementById('labelerDeletePhotoButton');

    let classes = ['plastic_bottle', 'other_plastic', 'plastic_wrapper', 'paper', 'metal_can', 'aluminum_can'];
    let allItems = [];
    let filteredItems = [];
    let currentIndex = 0;
    let statusFilter = 'unlabeled';
    let categoryFilter = 'all';
    let activeClassId = 0;

    let currentImage = null;
    let currentBoxes = [];
    let selectedBoxIndex = -1;
    let dirty = false;
    let busy = false;
    let loadSeq = 0;

    let dragMode = null; // 'draw' | 'move' | 'resize'
    let dragHandle = null;
    let dragStart = null;
    let dragBoxSnapshot = null;
    let draftRect = null;
    let hoverPoint = null;

    const currentItem = () => filteredItems[currentIndex] ?? null;

    const updateSummary = (summary) => {
        if (!summary) return;
        const total = Number(summary.total_waste ?? 0);
        const labeled = Number(summary.labeled_waste ?? 0);
        const pct = total > 0 ? Math.round((labeled / total) * 100) : 0;
        if (progressBadge) {
            progressBadge.textContent = `${labeled} / ${total} waste labeled (${pct}%)`;
        }
        if (backgroundBadge) {
            backgroundBadge.textContent = `${Number(summary.background_ready ?? 0)} background ready`;
        }
        if (progressBar) {
            progressBar.style.width = `${pct}%`;
        }
    };

    const highlightActiveClass = () => {
        classButtons.forEach((btn) => {
            const isSelected = Number(btn.dataset.labelerClass) === activeClassId;
            btn.classList.toggle('ring-2', isSelected);
            btn.classList.toggle('ring-emerald-600', isSelected);
            btn.classList.toggle('bg-emerald-50', isSelected);
            btn.classList.toggle('border-emerald-400', isSelected);
        });
    };

    const setActiveClass = (classId, updateSelectedBox = true) => {
        activeClassId = Math.max(0, Math.min(classes.length - 1, Number(classId) || 0));
        if (updateSelectedBox && selectedBoxIndex >= 0 && currentBoxes[selectedBoxIndex]) {
            currentBoxes[selectedBoxIndex] = {
                ...currentBoxes[selectedBoxIndex],
                class_id: activeClassId,
            };
            dirty = true;
            renderBoxList();
            draw();
        }
        highlightActiveClass();
    };

    const renderBoxList = () => {
        if (boxCountEl) {
            boxCountEl.textContent = String(currentBoxes.length);
        }
        if (!boxList) return;
        if (!currentBoxes.length) {
            boxList.innerHTML = '<p class="text-xs text-zinc-400">No boxes yet — drag on the image to draw one.</p>';
            return;
        }
        boxList.replaceChildren(...currentBoxes.map((box, index) => {
            const row = document.createElement('div');
            const isSel = index === selectedBoxIndex;
            row.className = `flex items-center justify-between gap-2 rounded-lg border px-2.5 py-1.5 text-xs ${isSel ? 'border-emerald-400 bg-emerald-50/70' : 'border-zinc-200 bg-white'}`;

            const selectBtn = document.createElement('button');
            selectBtn.type = 'button';
            selectBtn.className = 'flex min-w-0 flex-1 items-center gap-2 text-left';
            const dot = document.createElement('span');
            dot.className = 'size-2.5 shrink-0 rounded-full';
            dot.style.backgroundColor = CLASS_COLORS[box.class_id] ?? '#10b981';
            const label = document.createElement('span');
            label.className = 'truncate font-medium text-zinc-800';
            const sizePct = `${Math.round(box.w * 100)}×${Math.round(box.h * 100)}%`;
            label.textContent = `${classes[box.class_id] ?? box.class_id} (${sizePct})`;
            selectBtn.append(dot, label);
            selectBtn.addEventListener('click', () => {
                selectedBoxIndex = index;
                activeClassId = box.class_id;
                highlightActiveClass();
                renderBoxList();
                draw();
            });

            const delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.className = 'rounded px-1.5 py-0.5 font-semibold text-red-700 hover:bg-red-100';
            delBtn.title = 'Remove box';
            delBtn.textContent = '×';
            delBtn.addEventListener('click', () => removeBox(index));

            row.append(selectBtn, delBtn);
            return row;
        }));
    };

    const removeBox = (index) => {
        if (index < 0 || index >= currentBoxes.length) return;
        currentBoxes.splice(index, 1);
        selectedBoxIndex = currentBoxes.length ? Math.min(index, currentBoxes.length - 1) : -1;
        dirty = true;
        renderBoxList();
        draw();
    };

    const syncButtons = () => {
        const hasItem = Boolean(currentItem());
        [prevBtn, nextBtn, suggestBtn, clearBtn, saveNextBtn, deletePhotoBtn].forEach((btn) => {
            if (btn) btn.disabled = busy || !hasItem;
        });
        if (prevBtn) prevBtn.disabled = busy || currentIndex <= 0;
        if (nextBtn) nextBtn.disabled = busy || currentIndex >= filteredItems.length - 1;
    };

    const draw = () => {
        if (!currentImage || !canvas.width || !canvas.height) {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            return;
        }
        const cw = canvas.width;
        const ch = canvas.height;
        ctx.clearRect(0, 0, cw, ch);
        ctx.drawImage(currentImage, 0, 0, cw, ch);

        if (dragMode === 'draw' && hoverPoint) {
            ctx.save();
            ctx.strokeStyle = 'rgba(255,255,255,0.45)';
            ctx.lineWidth = 1;
            ctx.setLineDash([4, 4]);
            ctx.beginPath();
            ctx.moveTo(hoverPoint.x * cw, 0);
            ctx.lineTo(hoverPoint.x * cw, ch);
            ctx.moveTo(0, hoverPoint.y * ch);
            ctx.lineTo(cw, hoverPoint.y * ch);
            ctx.stroke();
            ctx.restore();
        }

        currentBoxes.forEach((box, index) => {
            const { x1, y1, x2, y2 } = toRect(box);
            const px = x1 * cw;
            const py = y1 * ch;
            const pw = (x2 - x1) * cw;
            const ph = (y2 - y1) * ch;
            const color = CLASS_COLORS[box.class_id] ?? '#10b981';
            const isSel = index === selectedBoxIndex;

            ctx.save();
            ctx.fillStyle = isSel ? `${color}2e` : `${color}18`;
            ctx.fillRect(px, py, pw, ph);
            ctx.strokeStyle = color;
            ctx.lineWidth = isSel ? 3 : 2;
            ctx.strokeRect(px, py, pw, ph);

            const tag = `${classes[box.class_id] ?? box.class_id}`;
            ctx.font = '600 12px system-ui, sans-serif';
            const textW = ctx.measureText(tag).width + 10;
            const labelX = Math.max(0, Math.min(px, cw - textW));
            const labelY = py >= 22 ? py - 22 : py + 2;
            ctx.fillStyle = color;
            ctx.fillRect(labelX, labelY, textW, 20);
            ctx.fillStyle = '#ffffff';
            ctx.fillText(tag, labelX + 5, labelY + 14);

            if (isSel) {
                for (const pt of handlePoints(box)) {
                    const hx = pt.x * cw;
                    const hy = pt.y * ch;
                    ctx.fillStyle = '#ffffff';
                    ctx.strokeStyle = '#18181b';
                    ctx.lineWidth = 2;
                    ctx.fillRect(hx - 5, hy - 5, 10, 10);
                    ctx.strokeRect(hx - 5, hy - 5, 10, 10);
                }
            }
            ctx.restore();
        });

        if (draftRect) {
            const left = Math.min(draftRect.x1, draftRect.x2) * cw;
            const top = Math.min(draftRect.y1, draftRect.y2) * ch;
            const width = Math.abs(draftRect.x2 - draftRect.x1) * cw;
            const height = Math.abs(draftRect.y2 - draftRect.y1) * ch;
            const color = CLASS_COLORS[activeClassId] ?? '#10b981';
            ctx.save();
            ctx.fillStyle = `${color}28`;
            ctx.fillRect(left, top, width, height);
            ctx.strokeStyle = color;
            ctx.lineWidth = 2.5;
            ctx.setLineDash([6, 4]);
            ctx.strokeRect(left, top, width, height);
            ctx.restore();
        }
    };

    const getNormalizedPoint = (event) => {
        const rect = canvas.getBoundingClientRect();
        if (!rect.width || !rect.height) return { x: 0, y: 0 };
        const x = Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width));
        const y = Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height));
        return { x, y };
    };

    const handleRadius = () => {
        const rect = canvas.getBoundingClientRect();
        const pxRadius = 11;
        return {
            rx: rect.width > 0 ? pxRadius / rect.width : 0.025,
            ry: rect.height > 0 ? pxRadius / rect.height : 0.025,
        };
    };

    const suggestBoxes = async (silentIfEmpty = false) => {
        const item = currentItem();
        if (!item || busy) return;
        busy = true;
        syncButtons();
        setMessage(messageEl, `Requesting YOLO26n suggestion for ${item.filename}...`, 'secondary');
        try {
            const data = await requestJson(dashboard.urls.datasetLabelsSuggest, {
                method: 'POST',
                body: JSON.stringify({
                    category: item.category,
                    filename: item.filename,
                }),
            });
            const suggested = Array.isArray(data.boxes) ? data.boxes : [];
            if (suggested.length) {
                currentBoxes = suggested.map((b) => ({
                    class_id: Number(b.class_id),
                    cx: Number(b.cx),
                    cy: Number(b.cy),
                    w: Number(b.w),
                    h: Number(b.h),
                }));
                selectedBoxIndex = 0;
                activeClassId = currentBoxes[0].class_id;
                dirty = true;
                highlightActiveClass();
                renderBoxList();
                draw();
                setMessage(messageEl, data.message || 'Suggested box loaded — drag handles to adjust, then Save.', 'info');
            } else if (!silentIfEmpty) {
                setMessage(messageEl, data.message || 'No auto-suggestion found — click and drag to draw the box.', 'warning');
            }
        } catch (error) {
            setMessage(messageEl, error.message || 'Auto-suggest unavailable — draw the box manually.', 'warning');
        } finally {
            busy = false;
            syncButtons();
        }
    };

    const loadCurrentItem = async () => {
        const seq = ++loadSeq;
        const item = currentItem();
        dragMode = null;
        draftRect = null;
        dirty = false;

        if (!item) {
            currentImage = null;
            currentBoxes = [];
            selectedBoxIndex = -1;
            canvas.classList.add('hidden');
            emptyState?.classList.remove('hidden');
            emptyState?.classList.add('flex');
            if (counterEl) counterEl.textContent = '0 / 0';
            if (filenameEl) filenameEl.textContent = 'All done for this filter!';
            setPill(itemStatusBadge, 'success', 'Done');
            renderBoxList();
            syncButtons();
            return;
        }

        canvas.classList.remove('hidden');
        emptyState?.classList.add('hidden');
        emptyState?.classList.remove('flex');

        currentBoxes = (item.boxes ?? []).map((b) => ({ ...b }));
        selectedBoxIndex = currentBoxes.length ? 0 : -1;
        activeClassId = currentBoxes.length ? currentBoxes[0].class_id : item.default_class_id;
        highlightActiveClass();
        renderBoxList();

        if (counterEl) {
            counterEl.textContent = `Photo ${currentIndex + 1} of ${filteredItems.length} (${item.category})`;
        }
        if (filenameEl) {
            filenameEl.textContent = item.filename;
        }
        setPill(itemStatusBadge, item.labeled ? 'success' : 'warning', item.labeled ? 'Labeled' : 'Unlabeled');
        syncButtons();

        const img = new Image();
        img.decoding = 'async';
        img.onload = () => {
            if (seq !== loadSeq) return;
            currentImage = img;
            canvas.width = img.naturalWidth || 800;
            canvas.height = img.naturalHeight || 600;
            draw();
            setMessage(
                messageEl,
                item.labeled
                    ? 'Loaded saved boxes — edit handles if needed or press Enter to keep & move on.'
                    : `Drag a tight box around the ${classes[activeClassId] ?? 'waste'}, or press A to suggest a box.`,
                'secondary',
            );
            if (!item.labeled && autoSuggestToggle?.checked && currentBoxes.length === 0) {
                suggestBoxes(true);
            }
        };
        img.onerror = () => {
            if (seq !== loadSeq) return;
            setMessage(messageEl, `Could not load ${item.filename}.`, 'danger');
        };
        img.src = item.image_url;
    };

    const applyFilters = (preserveKey = null) => {
        filteredItems = allItems.filter((item) => {
            if (categoryFilter !== 'all' && item.category !== categoryFilter) return false;
            if (statusFilter === 'unlabeled' && item.labeled) return false;
            if (statusFilter === 'labeled' && !item.labeled) return false;
            return true;
        });

        if (preserveKey) {
            const idx = filteredItems.findIndex((it) => `${it.category}/${it.filename}` === preserveKey);
            currentIndex = idx >= 0 ? idx : Math.min(currentIndex, Math.max(0, filteredItems.length - 1));
        } else {
            currentIndex = Math.min(currentIndex, Math.max(0, filteredItems.length - 1));
        }

        statusButtons.forEach((btn) => {
            const active = btn.dataset.labelerStatus === statusFilter;
            btn.classList.toggle('bg-white', active);
            btn.classList.toggle('font-semibold', active);
            btn.classList.toggle('text-zinc-900', active);
            btn.classList.toggle('shadow-2xs', active);
            btn.classList.toggle('text-zinc-600', !active);
        });

        loadCurrentItem();
    };

    const saveAndAdvance = async () => {
        const item = currentItem();
        if (!item || busy) return;
        if (!currentBoxes.length && !window.confirm('Save 0 boxes for this waste photo? (Click Cancel to draw a box first.)')) {
            return;
        }

        busy = true;
        syncButtons();
        setMessage(messageEl, `Saving labels for ${item.filename}...`, 'secondary');
        try {
            const data = await requestJson(dashboard.urls.datasetLabels, {
                method: 'POST',
                body: JSON.stringify({
                    category: item.category,
                    filename: item.filename,
                    boxes: currentBoxes.map(({ class_id, cx, cy, w, h }) => ({ class_id, cx, cy, w, h })),
                }),
            });
            item.labeled = true;
            item.boxes = (data.boxes ?? currentBoxes).map((b) => ({ ...b }));
            dirty = false;
            updateSummary(data.summary);
            setMessage(messageEl, data.message || 'Labels saved.', 'success');

            if (statusFilter === 'unlabeled') {
                applyFilters();
            } else if (currentIndex < filteredItems.length - 1) {
                currentIndex++;
                loadCurrentItem();
            } else {
                loadCurrentItem();
            }
        } catch (error) {
            setMessage(messageEl, error.message || 'Could not save labels.', 'danger');
        } finally {
            busy = false;
            syncButtons();
        }
    };

    const deleteCurrentPhoto = async () => {
        const item = currentItem();
        if (!item || busy || !dashboard.urls?.datasetCapture) return;
        if (!window.confirm(`Permanently delete ${item.category}/${item.filename}?`)) {
            return;
        }
        busy = true;
        syncButtons();
        try {
            await requestJson(dashboard.urls.datasetCapture, {
                method: 'DELETE',
                body: JSON.stringify({ category: item.category, filename: item.filename }),
            });
            allItems = allItems.filter((it) => !(it.category === item.category && it.filename === item.filename));
            setMessage(messageEl, `Deleted ${item.category}/${item.filename}.`, 'warning');
            await fetchDataset(false);
        } catch (error) {
            setMessage(messageEl, error.message || 'Could not delete photo.', 'danger');
        } finally {
            busy = false;
            syncButtons();
        }
    };

    const fetchDataset = async (resetIndex = true) => {
        busy = true;
        syncButtons();
        try {
            const data = await requestJson(dashboard.urls.datasetLabels, { method: 'GET' });
            classes = Array.isArray(data.classes) && data.classes.length ? data.classes : classes;
            allItems = Array.isArray(data.items) ? data.items : [];
            updateSummary(data.summary);
            if (resetIndex) {
                currentIndex = 0;
            }
            applyFilters();
        } catch (error) {
            setMessage(messageEl, error.message || 'Could not load dataset captures.', 'danger');
        } finally {
            busy = false;
            syncButtons();
        }
    };

    canvas.addEventListener('pointerdown', (event) => {
        if (!currentImage || busy) return;
        event.preventDefault();
        canvas.setPointerCapture?.(event.pointerId);
        const pt = getNormalizedPoint(event);
        const { rx, ry } = handleRadius();

        if (selectedBoxIndex >= 0 && currentBoxes[selectedBoxIndex]) {
            const handle = hitTestHandle(currentBoxes[selectedBoxIndex], pt.x, pt.y, rx, ry);
            if (handle) {
                dragMode = 'resize';
                dragHandle = handle;
                dragStart = pt;
                dragBoxSnapshot = { ...currentBoxes[selectedBoxIndex] };
                return;
            }
        }

        const hitIdx = hitTestBox(currentBoxes, pt.x, pt.y);
        if (hitIdx >= 0) {
            selectedBoxIndex = hitIdx;
            activeClassId = currentBoxes[hitIdx].class_id;
            highlightActiveClass();
            renderBoxList();
            dragMode = 'move';
            dragStart = pt;
            dragBoxSnapshot = { ...currentBoxes[hitIdx] };
            draw();
            return;
        }

        dragMode = 'draw';
        dragStart = pt;
        draftRect = { x1: pt.x, y1: pt.y, x2: pt.x, y2: pt.y };
        hoverPoint = pt;
        draw();
    });

    canvas.addEventListener('pointermove', (event) => {
        if (!currentImage) return;
        const pt = getNormalizedPoint(event);
        hoverPoint = pt;

        if (dragMode === 'resize' && dragHandle && selectedBoxIndex >= 0 && dragBoxSnapshot) {
            currentBoxes[selectedBoxIndex] = resizeBoxByHandle(dragBoxSnapshot, dragHandle, pt.x, pt.y);
            dirty = true;
            draw();
            return;
        }

        if (dragMode === 'move' && dragStart && selectedBoxIndex >= 0 && dragBoxSnapshot) {
            currentBoxes[selectedBoxIndex] = moveBox(dragBoxSnapshot, pt.x - dragStart.x, pt.y - dragStart.y);
            dirty = true;
            draw();
            return;
        }

        if (dragMode === 'draw' && draftRect) {
            draftRect.x2 = pt.x;
            draftRect.y2 = pt.y;
            draw();
            return;
        }

        const { rx, ry } = handleRadius();
        if (selectedBoxIndex >= 0 && currentBoxes[selectedBoxIndex]) {
            const handle = hitTestHandle(currentBoxes[selectedBoxIndex], pt.x, pt.y, rx, ry);
            if (handle) {
                canvas.style.cursor = HANDLE_CURSORS[handle] ?? 'crosshair';
                return;
            }
        }
        const hoverIdx = hitTestBox(currentBoxes, pt.x, pt.y);
        canvas.style.cursor = hoverIdx >= 0 ? 'move' : 'crosshair';
    });

    const finishDrag = () => {
        if (dragMode === 'draw' && draftRect) {
            const w = Math.abs(draftRect.x2 - draftRect.x1);
            const h = Math.abs(draftRect.y2 - draftRect.y1);
            if (w >= 0.012 && h >= 0.012) {
                currentBoxes.push(fromRect(draftRect, activeClassId));
                selectedBoxIndex = currentBoxes.length - 1;
                dirty = true;
                renderBoxList();
            }
        } else if (dragMode === 'move' || dragMode === 'resize') {
            renderBoxList();
        }
        dragMode = null;
        dragHandle = null;
        dragStart = null;
        dragBoxSnapshot = null;
        draftRect = null;
        draw();
    };

    canvas.addEventListener('pointerup', finishDrag);
    canvas.addEventListener('pointercancel', finishDrag);

    classButtons.forEach((btn) => {
        btn.addEventListener('click', () => setActiveClass(Number(btn.dataset.labelerClass), true));
    });

    categorySelect?.addEventListener('change', () => {
        categoryFilter = categorySelect.value;
        currentIndex = 0;
        applyFilters();
    });

    statusButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            statusFilter = btn.dataset.labelerStatus;
            currentIndex = 0;
            applyFilters();
        });
    });

    prevBtn?.addEventListener('click', () => {
        if (currentIndex > 0) {
            currentIndex--;
            loadCurrentItem();
        }
    });
    nextBtn?.addEventListener('click', () => {
        if (currentIndex < filteredItems.length - 1) {
            currentIndex++;
            loadCurrentItem();
        }
    });
    suggestBtn?.addEventListener('click', () => suggestBoxes(false));
    clearBtn?.addEventListener('click', () => {
        currentBoxes = [];
        selectedBoxIndex = -1;
        dirty = true;
        renderBoxList();
        draw();
    });
    saveNextBtn?.addEventListener('click', saveAndAdvance);
    deletePhotoBtn?.addEventListener('click', deleteCurrentPhoto);

    document.addEventListener('keydown', (event) => {
        const tag = event.target?.tagName?.toLowerCase();
        if (['input', 'select', 'textarea'].includes(tag) || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            saveAndAdvance();
        } else if (event.key === 'a' || event.key === 'A') {
            event.preventDefault();
            suggestBoxes(false);
        } else if (event.key === 'c' || event.key === 'C') {
            event.preventDefault();
            currentBoxes = [];
            selectedBoxIndex = -1;
            dirty = true;
            renderBoxList();
            draw();
        } else if ((event.key === 'Delete' || event.key === 'Backspace') && selectedBoxIndex >= 0) {
            event.preventDefault();
            removeBox(selectedBoxIndex);
        } else if (event.key === 'ArrowLeft' && currentIndex > 0) {
            event.preventDefault();
            currentIndex--;
            loadCurrentItem();
        } else if (event.key === 'ArrowRight' && currentIndex < filteredItems.length - 1) {
            event.preventDefault();
            currentIndex++;
            loadCurrentItem();
        } else if (/^[1-6]$/.test(event.key)) {
            event.preventDefault();
            setActiveClass(Number(event.key) - 1, true);
        }
    });

    fetchDataset(true);
}
