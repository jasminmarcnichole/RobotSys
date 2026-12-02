const MIN_SIZE = 0.01;

export function toRect(box) {
    const x1 = Number(box.cx) - Number(box.w) / 2;
    const y1 = Number(box.cy) - Number(box.h) / 2;
    const x2 = Number(box.cx) + Number(box.w) / 2;
    const y2 = Number(box.cy) + Number(box.h) / 2;

    return { x1, y1, x2, y2 };
}

export function fromRect(rect, classId = 0) {
    const left = Math.max(0, Math.min(1, Math.min(rect.x1, rect.x2)));
    const right = Math.max(0, Math.min(1, Math.max(rect.x1, rect.x2)));
    const top = Math.max(0, Math.min(1, Math.min(rect.y1, rect.y2)));
    const bottom = Math.max(0, Math.min(1, Math.max(rect.y1, rect.y2)));

    const w = Math.max(MIN_SIZE, Math.min(1, right - left));
    const h = Math.max(MIN_SIZE, Math.min(1, bottom - top));
    const cx = Math.max(w / 2, Math.min(1 - w / 2, left + (right - left) / 2));
    const cy = Math.max(h / 2, Math.min(1 - h / 2, top + (bottom - top) / 2));

    return {
        class_id: Number(classId),
        cx: Number(cx.toFixed(6)),
        cy: Number(cy.toFixed(6)),
        w: Number(w.toFixed(6)),
        h: Number(h.toFixed(6)),
    };
}

export function moveBox(box, dx, dy) {
    const w = Math.max(MIN_SIZE, Math.min(1, Number(box.w)));
    const h = Math.max(MIN_SIZE, Math.min(1, Number(box.h)));
    const cx = Math.max(w / 2, Math.min(1 - w / 2, Number(box.cx) + dx));
    const cy = Math.max(h / 2, Math.min(1 - h / 2, Number(box.cy) + dy));

    return {
        ...box,
        cx: Number(cx.toFixed(6)),
        cy: Number(cy.toFixed(6)),
        w: Number(w.toFixed(6)),
        h: Number(h.toFixed(6)),
    };
}

export function resizeBoxByHandle(box, handle, nx, ny) {
    const clampedX = Math.max(0, Math.min(1, nx));
    const clampedY = Math.max(0, Math.min(1, ny));
    const rect = toRect(box);

    if (handle.includes('w')) {
        rect.x1 = Math.min(clampedX, rect.x2 - MIN_SIZE);
    }
    if (handle.includes('e')) {
        rect.x2 = Math.max(clampedX, rect.x1 + MIN_SIZE);
    }
    if (handle.includes('n')) {
        rect.y1 = Math.min(clampedY, rect.y2 - MIN_SIZE);
    }
    if (handle.includes('s')) {
        rect.y2 = Math.max(clampedY, rect.y1 + MIN_SIZE);
    }

    return fromRect(rect, box.class_id);
}

export function handlePoints(box) {
    const { x1, y1, x2, y2 } = toRect(box);
    const mx = (x1 + x2) / 2;
    const my = (y1 + y2) / 2;

    return [
        { name: 'nw', x: x1, y: y1 },
        { name: 'n', x: mx, y: y1 },
        { name: 'ne', x: x2, y: y1 },
        { name: 'e', x: x2, y: my },
        { name: 'se', x: x2, y: y2 },
        { name: 's', x: mx, y: y2 },
        { name: 'sw', x: x1, y: y2 },
        { name: 'w', x: x1, y: my },
    ];
}

export function hitTestHandle(box, nx, ny, radiusX = 0.02, radiusY = 0.025) {
    if (!box) {
        return null;
    }

    for (const point of handlePoints(box)) {
        if (Math.abs(nx - point.x) <= radiusX && Math.abs(ny - point.y) <= radiusY) {
            return point.name;
        }
    }

    return null;
}

export function hitTestBox(boxes, nx, ny) {
    for (let index = boxes.length - 1; index >= 0; index--) {
        const { x1, y1, x2, y2 } = toRect(boxes[index]);
        if (nx >= x1 && nx <= x2 && ny >= y1 && ny <= y2) {
            return index;
        }
    }

    return -1;
}
