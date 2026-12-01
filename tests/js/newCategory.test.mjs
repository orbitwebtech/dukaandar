// Issue #3: product form "+ Add New Category" logic (resources/js/lib/newCategory.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/newCategory.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { categoryOptionsFor, newCategoryRequestOptions, NEW_CATEGORY } from '../../resources/js/lib/newCategory.js';

const CATS = [{ id: 3, name: 'Kurtas' }, { id: 7, name: 'Shirts' }];

/** Records the useForm calls the request callbacks make, and the resulting form state. */
function fakeForm(initial = {}) {
    const state = { data: { name: 'Typed name', sku: 'TYPED-SKU', category_id: '', ...initial.data }, errors: { ...initial.errors } };
    return {
        state,
        setData: (key, value) => { state.data[key] = value; },
        setError: (key, value) => { state.errors[key] = value; },
        clearErrors: (...keys) => { keys.forEach((k) => delete state.errors[k]); },
    };
}

test('options: store categories plus "+ Add New Category" last when the user can create categories', () => {
    assert.deepEqual(categoryOptionsFor(CATS, true), [
        { value: 3, label: 'Kurtas' }, { value: 7, label: 'Shirts' }, { value: NEW_CATEGORY, label: '+ Add New Category' },
    ]);
});

test('options: no "+ Add New Category" without categories.create', () => {
    assert.deepEqual(categoryOptionsFor(CATS, false), [{ value: 3, label: 'Kurtas' }, { value: 7, label: 'Shirts' }]);
    assert.ok(!categoryOptionsFor([], false).some((o) => o.value === NEW_CATEGORY));
    assert.deepEqual(categoryOptionsFor(undefined, true), [{ value: NEW_CATEGORY, label: '+ Add New Category' }]);
});

test('request keeps the form state and the scroll position', () => {
    const o = newCategoryRequestOptions(fakeForm());
    assert.equal(o.preserveState, true);
    assert.equal(o.preserveScroll, true);
});

test('created: the new category (page.flash.newCategory) is selected and a category error is cleared', () => {
    const f = fakeForm({ errors: { category_id: 'This category already exists.', name: 'product name error stays' } });
    newCategoryRequestOptions(f).onSuccess({ props: {}, flash: { newCategory: { id: 42, name: 'Belts' } } });
    assert.equal(f.state.data.category_id, 42);
    assert.equal(f.state.errors.category_id, undefined);
    assert.equal(f.state.errors.name, 'product name error stays');          // other errors untouched
    assert.equal(f.state.data.name, 'Typed name');                           // other form data untouched
    assert.equal(f.state.data.sku, 'TYPED-SKU');
});

test('success without flash data (e.g. no new category) changes nothing', () => {
    const f = fakeForm({ data: { category_id: 3 } });
    const o = newCategoryRequestOptions(f);
    o.onSuccess({ props: {}, flash: {} });
    o.onSuccess({ props: {} });
    o.onSuccess(undefined);
    assert.equal(f.state.data.category_id, 3);
});

test('the old page.props.newCategory location is not what the server sends', () => {
    const f = fakeForm();
    newCategoryRequestOptions(f).onSuccess({ props: { newCategory: { id: 9 } }, flash: {} });
    assert.equal(f.state.data.category_id, '');
});

for (const [label, msg] of [
    ['duplicate', 'This category already exists.'],
    ['empty / whitespace', 'The name field is required.'],
    ['too long', 'The name field must not be greater than 255 characters.'],
]) {
    test(`refused (${label}): the server's name error is shown under Category; selection and data kept`, () => {
        const f = fakeForm({ data: { category_id: 7 } });
        newCategoryRequestOptions(f).onError({ name: msg });
        assert.equal(f.state.errors.category_id, msg);
        assert.equal(f.state.errors.name, undefined);                       // never shown as a product-name error
        assert.equal(f.state.data.category_id, 7);
        assert.equal(f.state.data.name, 'Typed name');
    });
}

test('refused without a name error: a generic message is still shown', () => {
    const f = fakeForm();
    newCategoryRequestOptions(f).onError({});
    assert.equal(f.state.errors.category_id, 'Could not create the category.');
});
