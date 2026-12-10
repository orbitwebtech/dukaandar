// Customers Phase A: the customers form's limits - the same as the server's (CustomerController::customerRules(),
// App\Models\Customer constants), which checks them again.

/** FA-L2: the size preferences a customer can have (Customer::SIZES). */
export const CUSTOMER_SIZES = ['S', 'M', 'L', 'XL', 'XXL', 'Custom'];

/** CU-L4: the longest note, in characters (Customer::NOTES_MAX_LENGTH). */
export const NOTES_MAX_LENGTH = 5000;

/** FA-L3: the earliest birthdate / anniversary (Customer::EARLIEST_DATE); the latest is the shop's today. */
export const EARLIEST_DATE = '1900-01-01';

/**
 * FA-L2: a stored size preference as the form's list of sizes - only known sizes, each once, in the stored order.
 * Anything else stored (an object, a nested list, text, an unknown size) is left out, so the edit form always opens
 * (an object used to crash it) and sends only what the server accepts.
 */
export function sizePreferences(stored) {
    if (!Array.isArray(stored)) return [];
    return stored.filter((size, i) => CUSTOMER_SIZES.includes(size) && stored.indexOf(size) === i);
}
