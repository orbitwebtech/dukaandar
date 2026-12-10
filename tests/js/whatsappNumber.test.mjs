// Customers audit CU-H1: a WhatsApp number is stored as "+<country code><number>" however it is entered - a trunk 0
// ("09876543210"), the country code pasted or typed again ("+91 98765 43210", "91 9876543210"), or a plain number typed
// in the order form's customer search - on the customers form and the order form's quick-add alike.
// tests/fixtures/whatsapp_normalization.json is SHARED with tests/Feature/CustomerWhatsappNormalizationTest.php, which
// checks the server gives the same numbers. Node's built-in test runner, no dependencies:
//   node --test tests/js/whatsappNumber.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { normalizeWhatsapp, normalizePhone, waLink, TRUNK_ZERO_CODES, TEN_DIGIT_MOBILE_PATTERNS } from '../../resources/js/lib/whatsapp.js';
import { combinePhone, splitPhone } from '../../resources/js/lib/countryCodes.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/whatsapp_normalization.json', import.meta.url), 'utf8'));

test('normalizeWhatsapp gives exactly the numbers the server stores (shared fixture)', () => {
    assert.ok(fixture.normalize.length >= 30);
    for (const [input, expected] of fixture.normalize) {
        assert.equal(normalizeWhatsapp(input), expected, JSON.stringify(input));
    }
});

test('every way of entering 98765 43210 becomes +919876543210', () => {
    for (const typed of fixture.indian_formats) {
        assert.equal(normalizeWhatsapp(typed), '+919876543210', typed);
    }
});

test('combinePhone: what the number box sends for the country code picked', () => {
    for (const [dial, typed, sent] of fixture.combine) {
        assert.equal(combinePhone(dial, typed), sent, `${dial} + ${JSON.stringify(typed)}`);
    }
});

test('combinePhone: India is fixed whatever is typed in the box, and the result is already normalised', () => {
    for (const typed of fixture.indian_formats) {
        const sent = combinePhone('+91', typed);
        assert.equal(sent, '+919876543210', typed);
        assert.equal(normalizeWhatsapp(sent), sent, 'the server keeps it unchanged');
    }
});

test('splitPhone: stored numbers and numbers typed in the order form\'s customer search', () => {
    for (const [value, dial, national] of fixture.split) {
        assert.deepEqual(splitPhone(value), { dial, national }, JSON.stringify(value));
    }
});

test('order quick-add: a number typed in the customer search is pre-filled and sent correctly (was Iran / Kazakhstan / Japan)', () => {
    for (const [typed, sent] of [
        ['9876543210', '+919876543210'], ['98765-43210', '+919876543210'], ['09876543210', '+919876543210'],
        ['+91 98765 43210', '+919876543210'], ['91 9876543210', '+919876543210'],
        ['7012345678', '+917012345678'], ['8123456789', '+918123456789'], ['6123456789', '+916123456789'],
    ]) {
        const { dial, national } = splitPhone(typed); // Orders/Form.jsx startNewCustomer()
        assert.equal(dial, '+91', typed);
        assert.equal(combinePhone(dial, national), sent, typed);
    }
});

test('the edit form round-trips a stored number unchanged, and repairs one saved wrongly before the fix', () => {
    for (const stored of ['+919876543210', '+919198765432', '+447911123456', '+14155550123', '+12425550123', '+971501234567', '+9779812345678']) {
        const { dial, national } = splitPhone(stored);
        assert.equal(combinePhone(dial, national), stored, stored);
    }
    for (const legacy of ['+9109876543210', '+91919876543210']) {
        const { dial, national } = splitPhone(legacy);
        assert.equal(combinePhone(dial, national), '+919876543210', legacy);
    }
});

test('WhatsApp links use the corrected number, including numbers saved wrongly before the fix', () => {
    for (const stored of ['+919876543210', '+9109876543210', '+91919876543210', '+9100919876543210', '9876543210', '09876543210', '+9876543210']) {
        assert.equal(waLink(stored), 'https://wa.me/919876543210', stored);
    }
    assert.equal(waLink('+919876543210', 'Hi'), 'https://wa.me/919876543210?text=Hi');
    assert.equal(waLink(''), '#');
});

test('WhatsApp links for other countries are unchanged', () => {
    // the link builder's existing rules for numbers that are not +91 numbers saved wrongly (unchanged by CU-H1)
    for (const [stored, digits] of [
        ['+447911123456', '447911123456'], ['+14155550123', '14155550123'], ['+971501234567', '971501234567'],
        ['+9779812345678', '9779812345678'], ['919876543210', '919876543210'],
        // Phase A (FA-L6, approved): '+4407911123456' (trunk 0 kept, saved before FA-L6) now links without the 0 - see below
    ]) {
        assert.equal(normalizePhone(stored), digits, stored);
        assert.equal(waLink(stored), `https://wa.me/${digits}`, stored);
    }
});

// ---------------------------------------------------------------------------------------------- Customers Phase A

test('Phase A: the country code list and mobile-pattern table are the shared fixture\'s (the same as the server\'s)', () => {
    assert.deepEqual(TRUNK_ZERO_CODES, fixture.trunk_zero_codes);
    assert.deepEqual(TEN_DIGIT_MOBILE_PATTERNS, fixture.ten_digit_mobile_patterns);
    assert.equal(Object.keys(TEN_DIGIT_MOBILE_PATTERNS).length, 44);
    assert.ok(!TRUNK_ZERO_CODES.includes('91'), 'India keeps its own rule');
    for (const kept of ['39', '378', '225', '229', '241', '242', '250', '226', '1', '7', '34', '65']) {
        assert.ok(!TRUNK_ZERO_CODES.includes(kept), `+${kept} keeps its 0`);
    }
    // correction M1: codes whose 10-digit-in-total numbers are only landlines have no mobile pattern (no new exceptions)
    for (const landlineOnly of ['60', '62', '63', '66', '82', '86', '880', '91']) {
        assert.ok(!(landlineOnly in TEN_DIGIT_MOBILE_PATTERNS), `+${landlineOnly}`);
    }
    // calling codes never begin with one another, so a number matches at most one code of a list
    for (const list of [TRUNK_ZERO_CODES, Object.keys(TEN_DIGIT_MOBILE_PATTERNS)]) {
        for (const a of list) for (const b of list) if (a !== b) assert.ok(!b.startsWith(a), `${a} / ${b}`);
    }
});

test('Phase A (FA-M1): WhatsApp links of every stored number in the shared fixture', () => {
    for (const [stored, digits] of fixture.links) {
        assert.equal(normalizePhone(stored), digits, stored);
        assert.equal(waLink(stored), `https://wa.me/${digits}`, stored);
    }
});

test('Phase A (FA-M1): a foreign number of "+" and 10 digits keeps its country (was sent to +91)', () => {
    for (const [country, stored] of [
        ['Singapore', '+65 9123 4567'], ['New Zealand', '+64 21 123 456'], ['Brunei', '+673 712 3456'],
        ['Fiji', '+679 701 2345'], ['Maldives', '+960 771 2345'], ['Lebanon', '+961 3 123 456'],
        ['Myanmar', '+95 9 212 3456'], ['Norway', '+47 412 34 567'], ['Denmark', '+45 20 12 34 56'],
    ]) {
        const digits = stored.replace(/\D/g, '');
        assert.equal(digits.length, 10, country);
        assert.equal(waLink(stored), `https://wa.me/${digits}`, country);
        assert.equal(waLink(normalizeWhatsapp(stored)), `https://wa.me/${digits}`, `${country} as stored`);
    }
    // longer numbers were never changed, and still are not
    for (const [stored, digits] of [['+1 415 555 0123', '14155550123'], ['+44 7911 123456', '447911123456'],
        ['+971 50 123 4567', '971501234567'], ['+977 981 234 5678', '9779812345678']]) {
        assert.equal(waLink(stored), `https://wa.me/${digits}`, stored);
    }
});

test('Phase A (FA-M1): the CU-H1 repairs of Indian numbers are unchanged', () => {
    // saved before CU-H1 with a trunk 0, +91 typed twice, or without +91 ("+" and the 10 digits of a code that has no
    // 10-digit mobile numbers - here +98, +86, +62, +91 itself)
    for (const [stored, digits] of [
        ['+9109876543210', '919876543210'], ['+91919876543210', '919876543210'], ['+9100919876543210', '919876543210'],
        ['+9876543210', '919876543210'], ['+8612345678', '918612345678'], ['+6212345678', '916212345678'],
        ['+9198765432', '919198765432'],
    ]) {
        assert.equal(normalizePhone(stored), digits, stored);
    }
    // numbers without "+" (an owner's phone on Admin Organizations, typed numbers) keep every existing rule
    for (const [typed, digits] of [['9876543210', '919876543210'], ['09876543210', '919876543210'],
        ['98765 43210', '919876543210'], ['919876543210', '919876543210'], ['6591234567', '916591234567'],
        ['4741234567', '914741234567'], ['4407911123456', '4407911123456'], ['447911123456', '447911123456']]) {
        assert.equal(normalizePhone(typed), digits, typed);
    }
});

test('Phase A (FA-L6): one trunk 0 is dropped after a trunk-0 code; a 0 that is part of the number is kept', () => {
    for (const [typed, stored] of [
        ['+44 07911 123456', '+447911123456'], ['+49 0151 23456789', '+4915123456789'], ['+61 0412 345 678', '+61412345678'],
        ['+971 050 123 4567', '+971501234567'], ['+92 0300 1234567', '+923001234567'], ['+880 01712 345678', '+8801712345678'],
        ['+27 082 123 4567', '+27821234567'],
    ]) {
        assert.equal(normalizeWhatsapp(typed), stored, typed);
    }
    for (const [typed, stored] of [
        ['+39 06 1234 5678', '+390612345678'], ['+225 07 07 12 34 56', '+2250707123456'], ['+242 06 123 4567', '+242061234567'],
        ['+229 01 97 12 34 56', '+2290197123456'], ['+241 01 23 45 67', '+24101234567'], ['+34 0612 345 678', '+340612345678'],
        ['+1 0415 555 0123', '+104155550123'],
    ]) {
        assert.equal(normalizeWhatsapp(typed), stored, typed);
    }
    assert.equal(normalizeWhatsapp('+44 00 7911 123456'), '+4407911123456', 'one 0 only');
    // the number box: the country picked + a national number typed with its trunk 0
    assert.equal(combinePhone('+44', '07911 123456'), '+447911123456');
    assert.equal(combinePhone('+61', '0412 345 678'), '+61412345678');
    assert.equal(combinePhone('+39', '06 1234 5678'), '+390612345678');
    // a number saved before FA-L6 with the 0: shown and linked without it, and saved corrected from the edit form
    const { dial, national } = splitPhone('+4407911123456');
    assert.deepEqual({ dial, national }, { dial: '+44', national: '7911123456' });
    assert.equal(combinePhone(dial, national), '+447911123456');
    assert.equal(waLink('+4407911123456'), 'https://wa.me/447911123456');
});

// ------------------------------------------------------------------------------- Corrections H1 / M1 (independent review)

test('Correction H1: an old Indian number whose digits start with a trunk-0 code and a 0 keeps every digit and links to India', () => {
    const { h1 } = fixture.old_indian_numbers;
    assert.ok(h1.includes('+9405123456') && h1.includes('+9000123456') && h1.length >= 20);
    for (const stored of h1) {
        const india = `91${stored.slice(1)}`;
        assert.equal(normalizeWhatsapp(stored), stored, `${stored}: saved unchanged (was ${stored.slice(0, 3)} + one 0 dropped)`);
        assert.equal(normalizePhone(stored), india, `${stored}: link`);
        assert.equal(waLink(stored), `https://wa.me/${india}`, stored);
        // the edit form sends the stored value; what it saves still links to India
        assert.equal(waLink(normalizeWhatsapp(stored)), `https://wa.me/${india}`, `${stored} after saving`);
    }
    // the review's examples, exactly
    assert.equal(normalizeWhatsapp('+9405123456'), '+9405123456');
    assert.equal(normalizeWhatsapp('+9000123456'), '+9000123456');
    assert.equal(waLink('+9405123456'), 'https://wa.me/919405123456');
    assert.equal(waLink('+9000123456'), 'https://wa.me/919000123456');
    // the FA-L6 rule is unchanged for real foreign numbers typed with their trunk 0 (longer than 10 digits)
    assert.equal(normalizeWhatsapp('+94 077 123 4567'), '+94771234567');
    assert.equal(normalizeWhatsapp('+90 0532 123 4567'), '+905321234567');
    assert.equal(normalizeWhatsapp('+44 07911 123456'), '+447911123456');
});

test('Correction M1: a "+" and 10 digits number is foreign only when it matches the country\'s mobile pattern', () => {
    for (const stored of fixture.foreign_ten_digit_mobiles.numbers) {
        const digits = stored.slice(1);
        assert.equal(digits.length, 10, stored);
        assert.equal(normalizeWhatsapp(stored), stored, stored);
        assert.equal(waLink(stored), `https://wa.me/${digits}`, `${stored}: its own country`);
    }
    // the same codes, but not a mobile number of that country: an old Indian number, linked to India
    for (const stored of fixture.old_indian_numbers.m1) {
        assert.equal(normalizeWhatsapp(stored), stored, stored);
        assert.equal(waLink(stored), `https://wa.me/91${stored.slice(1)}`, `${stored}: India`);
    }
    // each code the review named: one real mobile number, one Indian number with the same code digits
    for (const [code, mobile, indian] of [
        ['65', '+6581234567', '+6512345678'], ['64', '+6421123456', '+6412345678'], ['95', '+9592123456', '+9512345678'],
        ['47', '+4740612345', '+4712345678'], ['45', '+4534412345', '+4512345678'], ['673', '+6737123456', '+6731234567'],
        ['679', '+6797012345', '+6791234567'], ['960', '+9607712345', '+9601234567'], ['961', '+9613123456', '+9611234567'],
    ]) {
        assert.ok(mobile.startsWith(`+${code}`) && indian.startsWith(`+${code}`), code);
        assert.equal(normalizePhone(mobile), mobile.slice(1), `+${code} mobile`);
        assert.equal(normalizePhone(indian), `91${indian.slice(1)}`, `+${code} not a mobile`);
    }
    // landline-only codes: unchanged - "+" and 10 digits is an old Indian number
    for (const stored of ['+6012345678', '+6212345678', '+6312345678', '+6612345678', '+8212345678', '+8612345678', '+8801234567']) {
        assert.equal(normalizePhone(stored), `91${stored.slice(1)}`, stored);
    }
    // numbers without "+" keep every existing rule (an owner's phone)
    assert.equal(normalizePhone('6581234567'), '916581234567');
    assert.equal(normalizePhone('9512345678'), '919512345678');
});
