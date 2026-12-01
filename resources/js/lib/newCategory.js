// "+ Add New Category" on the product form (Products/Form.jsx). Kept free of React/Inertia so it can be tested
// directly (tests/js/newCategory.test.mjs).

export const NEW_CATEGORY = '__new__';

/** Dropdown options: this store's categories, plus "+ Add New Category" only for users who may create one. */
export function categoryOptionsFor(categories, canCreate) {
    const options = (categories || []).map((c) => ({ value: c.id, label: c.name }));
    return canCreate ? [...options, { value: NEW_CATEGORY, label: '+ Add New Category' }] : options;
}

/**
 * Options for router.post('/categories'). The server answers with a redirect back to this form page:
 *  - created: one-time flash newCategory { id, name } -> select it in the form and clear any category error;
 *  - refused: errors.name (duplicate, empty, too long) -> shown under the Category field.
 * preserveState keeps everything typed in the product form; preserveScroll keeps the page where it is.
 */
export function newCategoryRequestOptions({ setData, setError, clearErrors }) {
    return {
        preserveState: true,
        preserveScroll: true,
        onSuccess: (page) => {
            const created = page?.flash?.newCategory;
            if (created && created.id != null) {
                setData('category_id', created.id);
                clearErrors('category_id');
            }
        },
        onError: (errors) => {
            setError('category_id', errors?.name || 'Could not create the category.');
        },
    };
}
