// P5: product image list logic (resources/js/lib/productImages.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/productImages.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    MAX_IMAGES, MAX_FILE_BYTES, MAX_TOTAL_BYTES, fromSaved, addFiles, makeMain, move, remove, payload, submitPlan,
    imageErrors, newBytes, hasNewFiles,
} from '../../resources/js/lib/productImages.js';

const KB = 1024;
const file = (name, size = 100 * KB, type = 'image/jpeg') => ({ name, size, type });
const saved = (...paths) => fromSaved(paths.map((p) => ({ path: p, url: `/storage/${p}`, thumb: `/storage/thumb-${p}` })));
const preview = (f) => `blob:${f.name}`;
const names = (items) => items.map((it) => (it.kind === 'saved' ? it.path : `new:${it.file.name}`));

test('saved images become editor items in the server order, Main Image first', () => {
    const items = saved('a.jpg', 'b.png');
    assert.deepEqual(names(items), ['a.jpg', 'b.png']);
    assert.equal(items[0].thumb, '/storage/thumb-a.jpg');
    assert.equal(new Set(items.map((i) => i.key)).size, 2, 'unique keys');
    assert.deepEqual(fromSaved(null), []);
});

test('new files are added after the saved ones with a preview', () => {
    const { items, errors, added } = addFiles(saved('a.jpg'), [file('x.jpg'), file('y.webp', 10 * KB, 'image/webp')], preview);
    assert.deepEqual(errors, []);
    assert.equal(added.length, 2);
    assert.deepEqual(names(items), ['a.jpg', 'new:x.jpg', 'new:y.webp']);
    assert.equal(items[1].url, 'blob:x.jpg', 'preview before saving');
    assert.ok(hasNewFiles(items));
    assert.equal(newBytes(items), 110 * KB);
});

test('wrong types and files over 2 MB are refused with a message', () => {
    const { items, errors } = addFiles([], [file('a.gif', 10, 'image/gif'), file('b.heic', 10, 'image/heic'),
        file('big.jpg', MAX_FILE_BYTES + 1), file('max.png', MAX_FILE_BYTES, 'image/png')], preview);
    assert.deepEqual(names(items), ['new:max.png'], 'exactly 2 MB is fine');
    assert.deepEqual(errors, ['"a.gif" is not a JPG, PNG or WebP image.', '"b.heic" is not a JPG, PNG or WebP image.', '"big.jpg" is larger than 2 MB.']);
});

test('at most five images in total; existing images count', () => {
    const { items, errors } = addFiles(saved('a', 'b', 'c'), [file('1.jpg'), file('2.jpg'), file('3.jpg')], preview);
    assert.equal(items.length, MAX_IMAGES);
    assert.deepEqual(names(items).slice(3), ['new:1.jpg', 'new:2.jpg']);
    assert.deepEqual(errors, ['"3.jpg" was not added: a product can have at most 5 images.']);
});

test('at most 6 MB of new images per save', () => {
    const two = MAX_FILE_BYTES;
    const { items, errors } = addFiles([], [file('1.jpg', two), file('2.jpg', two), file('3.jpg', two), file('4.jpg', 1)], preview);
    assert.equal(newBytes(items), MAX_TOTAL_BYTES, 'exactly 6 MB is fine');
    assert.equal(items.length, 3);
    assert.match(errors[0], /^"4\.jpg" was not added: new images can add up to 6 MB per save/);
});

test('any image can become the Main Image; the others keep their order', () => {
    const items = addFiles(saved('a', 'b', 'c'), [file('n.jpg')], preview).items;
    assert.deepEqual(names(makeMain(items, items[2].key)), ['c', 'a', 'b', 'new:n.jpg']);
    assert.deepEqual(names(makeMain(items, items[3].key)), ['new:n.jpg', 'a', 'b', 'c'], 'a new upload too');
    assert.equal(makeMain(items, items[0].key), items, 'already main: unchanged');
});

test('images move left and right; moving into place 0 makes it the Main Image', () => {
    const items = saved('a', 'b', 'c');
    assert.deepEqual(names(move(items, items[1].key, -1)), ['b', 'a', 'c']);
    assert.deepEqual(names(move(items, items[1].key, 1)), ['a', 'c', 'b']);
    assert.equal(move(items, items[0].key, -1), items, 'no move past the ends');
    assert.equal(move(items, items[2].key, 1), items);
});

test('removing an image records saved paths explicitly and promotes the next Main Image', () => {
    let state = { items: addFiles(saved('a', 'b'), [file('n.jpg')], preview).items, removed: [] };
    let r = remove(state.items, state.removed, state.items[0].key);
    assert.deepEqual(names(r.items), ['b', 'new:n.jpg'], 'b is now the Main Image');
    assert.deepEqual(r.removed, ['a']);
    assert.equal(r.dropped.path, 'a');

    r = remove(r.items, r.removed, r.items[1].key); // a new, unsaved file: nothing to remove on the server
    assert.deepEqual(r.removed, ['a']);
    assert.equal(r.dropped.kind, 'new');

    r = remove(r.items, r.removed, r.items[0].key);
    assert.deepEqual(r.items, [], 'empty: the placeholder is shown');
    assert.deepEqual(r.removed, ['a', 'b']);
    assert.deepEqual(remove(r.items, r.removed, 'nope').removed, ['a', 'b']);
});

test('the save payload sends removals and the order, never a list of images to keep', () => {
    const items = addFiles(saved('a', 'b'), [file('x.jpg'), file('y.png', 5, 'image/png')], preview).items;
    const withMain = makeMain(items, items[3].key); // y.png becomes Main
    const p = payload(withMain, ['old.jpg']);
    assert.deepEqual(p.image_order, ['new:0', 'saved:a', 'saved:b', 'new:1']);
    assert.deepEqual(p.new_images.map((f) => f.name), ['y.png', 'x.jpg'], 'files indexed as in image_order');
    assert.deepEqual(p.removed_images, ['old.jpg']);
    assert.deepEqual(Object.keys(p).sort(), ['image_order', 'new_images', 'removed_images']);
});

test('untouched images send no image fields at all (the server keeps them as they are)', () => {
    const items = saved('a');
    assert.deepEqual(submitPlan({ isEdit: true, touched: false, items, removed: [] }), { method: 'put', fields: {} });
    assert.deepEqual(submitPlan({ isEdit: false, touched: false, items: [], removed: [] }), { method: 'post', fields: {} });
});

test('an edit with new files goes as POST with _method=PUT (multipart); without files it stays a JSON PUT', () => {
    const withFile = addFiles(saved('a'), [file('n.jpg')], preview).items;
    const multipart = submitPlan({ isEdit: true, touched: true, items: withFile, removed: [] });
    assert.equal(multipart.method, 'post');
    assert.equal(multipart.fields._method, 'put');
    assert.equal(multipart.fields.new_images.length, 1);

    const json = submitPlan({ isEdit: true, touched: true, items: saved('b'), removed: ['a'] });
    assert.equal(json.method, 'put');
    assert.equal(json.fields._method, undefined);
    assert.deepEqual(json.fields, { new_images: [], image_order: ['saved:b'], removed_images: ['a'] });

    const create = submitPlan({ isEdit: false, touched: true, items: withFile, removed: [] });
    assert.equal(create.method, 'post');
    assert.equal(create.fields._method, undefined, 'a create is a POST already');
});

test('server image errors are picked out for the Images card', () => {
    assert.deepEqual(imageErrors({ name: 'x', new_images: 'too many', 'new_images.1': 'Image 2 bad', 'variants.0.price': 'p', removed_images: 'r' }),
        ['too many', 'Image 2 bad', 'r']);
    assert.deepEqual(imageErrors(undefined), []);
});
