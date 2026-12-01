// Orders audit H4 / F-5: the order form's customer picker. A customer matches by name (case-insensitive), by the
// number exactly as typed, or - when the query looks like a phone number (only digits, spaces, "+" and hyphens) - by
// its digits, so "98765 43210" or "+91 98765-43210" finds "+919876543210". The stored numbers' normalisation is
// unchanged (a leading trunk 0 is not stripped).

const digitsOf = (value) => String(value ?? '').replace(/\D/g, '');

export function customerMatches(customer, inputValue) {
    if (!inputValue) return true;
    const q = String(inputValue).toLowerCase();
    const name = customer?.name;
    const whatsapp = customer?.whatsapp;

    if (name && name.toLowerCase().includes(q)) return true;
    if (whatsapp && whatsapp.includes(q)) return true;

    const trimmed = String(inputValue).trim();
    if (!/^[\d\s+-]+$/.test(trimmed)) return false; // a text query: never matched by the digits it contains
    const queryDigits = digitsOf(trimmed);

    return queryDigits.length > 0 && digitsOf(whatsapp).includes(queryDigits);
}
