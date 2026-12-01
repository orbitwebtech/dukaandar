// Product images (P5). Pure functions: no React, no Inertia - unit-tested with node --test.
// The server repeats every rule (App\Support\ProductImages); these only give instant feedback in the form.
//
// Editor items, Main Image first:  { key, kind: 'saved' | 'new', path?, url, thumb, file? }
// A save sends explicit removals + the order (decision 9), never "the images to keep":
//   removed_images: saved paths the user removed,
//   image_order:    "saved:<path>" / "new:<index>" tokens, Main Image first,
//   new_images:     the new files, indexed as in image_order.

export const MAX_IMAGES = 5;
export const MAX_FILE_BYTES = 2048 * 1024;   // 2 MB per new image
export const MAX_TOTAL_BYTES = 6144 * 1024;  // 6 MB of new images per save
export const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
export const ACCEPT_ATTRIBUTE = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp';
export const HELP_TEXT = 'Up to 5 images · JPG, PNG or WebP · 2 MB each, 6 MB per save. The first image is the Main Image.';

let lastKey = 0;
const nextKey = () => `img-${++lastKey}`;

/** Saved images (the server's present() list, Main Image first) as editor items. */
export function fromSaved(saved = []) {
    return (saved || []).map((s) => ({ key: nextKey(), kind: 'saved', path: s.path, url: s.url, thumb: s.thumb || s.url }));
}

export const newBytes = (items) => items.reduce((sum, it) => sum + (it.kind === 'new' ? it.file?.size || 0 : 0), 0);
export const hasNewFiles = (items) => items.some((it) => it.kind === 'new');

/**
 * Adds picked files after the existing items. A file that is not JPG / PNG / WebP, over 2 MB, past the
 * 5-image limit or past 6 MB of new images is not added; each gets a message. Returns { items, errors, added }.
 */
export function addFiles(items, files, makePreview) {
    const errors = [];
    const added = [];
    const next = [...items];
    let bytes = newBytes(items);
    for (const file of Array.from(files || [])) {
        const name = file.name || 'This file';
        if (!ACCEPTED_TYPES.includes(file.type)) {
            errors.push(`"${name}" is not a JPG, PNG or WebP image.`);
        } else if (file.size > MAX_FILE_BYTES) {
            errors.push(`"${name}" is larger than 2 MB.`);
        } else if (next.length >= MAX_IMAGES) {
            errors.push(`"${name}" was not added: a product can have at most ${MAX_IMAGES} images.`);
        } else if (bytes + file.size > MAX_TOTAL_BYTES) {
            errors.push(`"${name}" was not added: new images can add up to 6 MB per save. Save first, then add more.`);
        } else {
            bytes += file.size;
            const item = { key: nextKey(), kind: 'new', file, url: makePreview ? makePreview(file) : null, thumb: null };
            next.push(item);
            added.push(item);
        }
    }

    return { items: next, errors, added };
}

/** Makes an image the Main Image: it moves to the front, the others keep their order. */
export function makeMain(items, key) {
    const i = items.findIndex((it) => it.key === key);
    if (i <= 0) return items;

    return [items[i], ...items.slice(0, i), ...items.slice(i + 1)];
}

/** Moves an image one place left (-1) or right (+1). Moving into place 0 makes it the Main Image. */
export function move(items, key, delta) {
    const i = items.findIndex((it) => it.key === key);
    const j = i + delta;
    if (i < 0 || j < 0 || j >= items.length) return items;
    const next = [...items];
    [next[i], next[j]] = [next[j], next[i]];

    return next;
}

/**
 * Removes an image. A saved image's path is added to the explicit removals; the next image automatically becomes
 * the Main Image when the first one goes. Returns { items, removed, dropped } (dropped: the removed item).
 */
export function remove(items, removed, key) {
    const dropped = items.find((it) => it.key === key);
    if (!dropped) return { items, removed, dropped: null };

    return {
        items: items.filter((it) => it.key !== key),
        removed: dropped.kind === 'saved' && !removed.includes(dropped.path) ? [...removed, dropped.path] : removed,
        dropped,
    };
}

/** The image fields of a save, as described at the top. */
export function payload(items, removed) {
    const files = [];
    const order = items.map((it) => (it.kind === 'saved' ? `saved:${it.path}` : `new:${files.push(it.file) - 1}`));

    return { new_images: files, image_order: order, removed_images: [...removed] };
}

/**
 * How the form submits. Untouched images: no image fields at all, so the server leaves them exactly as they are.
 * With new files the request is multipart; an edit then goes as POST with _method=PUT (PHP does not read
 * multipart PUT bodies). Without files the request stays JSON (PUT for an edit).
 * Returns { method: 'post' | 'put', fields }.
 */
export function submitPlan({ isEdit, touched, items, removed }) {
    const fields = touched ? payload(items, removed) : {};
    const files = touched && fields.new_images.length > 0;
    if (!isEdit) return { method: 'post', fields };
    if (files) return { method: 'post', fields: { ...fields, _method: 'put' } };

    return { method: 'put', fields };
}

/** Server-side image errors for the Images card (keys new_images, new_images.N, image_order, removed_images). */
export function imageErrors(errors = {}) {
    return Object.entries(errors || {})
        .filter(([key]) => /^(new_images|image_order|removed_images)(\.|$)/.test(key))
        .map(([, message]) => message);
}
