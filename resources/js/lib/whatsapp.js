// Default country code when a number doesn't include one (India)
const DEFAULT_COUNTRY_CODE = '91';

// Customers Phase A: country calling codes from Google libphonenumber's numbering-plan metadata (subscriber numbers:
// fixed-line, mobile, VoIP) - the same lists as App\Support\WhatsappNumber (keep in step; the shared fixture
// tests/fixtures/whatsapp_normalization.json checks both).
// FA-L6: the "0" right after these codes is a national trunk prefix, never part of the number ("+44 07911 123456" is
// "+447911123456"). India uses one too, with its own rule. A 0 of any other code is kept (e.g. +39, +225, +241).
export const TRUNK_ZERO_CODES = [
    '20', '211', '212', '213', '218', '231', '232', '233', '234', '243', '249', '251', '252', '254', '255', '256',
    '260', '261', '262', '263', '264', '265', '27', '291', '31', '32', '33', '353', '355', '358', '359', '370',
    '373', '374', '377', '380', '381', '382', '383', '385', '386', '387', '389', '40', '41', '421', '423', '43',
    '44', '46', '49', '508', '51', '53', '54', '55', '57', '58', '590', '591', '593', '594', '595', '596', '598',
    '60', '61', '62', '63', '64', '66', '686', '81', '82', '84', '850', '855', '856', '86', '880', '886', '90',
    '92', '93', '94', '95', '961', '962', '963', '964', '966', '967', '970', '971', '972', '976', '977',
    '98', '994', '995', '996',
];
// FA-M1 / NF-1 (correction M1): the MOBILE number pattern (libphonenumber <mobile><nationalNumberPattern>, the national
// number after the code) of every code whose mobile numbers can be "+" and 10 digits in total. A "+" and 10 digits
// value is that country's number only when the digits after the code match the pattern in full (Singapore
// +65 9123 4567) - not because of the code alone; any other is a 10-digit Indian number saved before CU-H1. Codes not
// listed (+60, +62, +63, +66, +82, +86, +880 ...) have no such mobile numbers - only landlines. Same table as
// WhatsappNumber::TEN_DIGIT_MOBILE_PATTERNS.
export const TEN_DIGIT_MOBILE_PATTERNS = {
    '220': String.raw`(?:(?:[23679]\d|4[015]|8(?:(?:3[35]|6[68]|99)\d|7(?:[27]\d|4[015])))\d|5(?:[0-489]\d|56))\d{4}|8[4-7]\d{5}`, // GM
    '231': String.raw`(?:(?:(?:22|33)0|555|7(?:6[01]|7\d)|88\d)\d|4(?:240|[67]))\d{5}|[56]\d{6}`, // LR
    '238': String.raw`(?:36|5[1-37-9]|9\d)\d{5}`, // CV
    '239': String.raw`900[5-9]\d{3}|9(?:0[1-9]|[89]\d)\d{4}`, // ST
    '241': String.raw`(?:(?:0[2-7]|7[467])\d|6(?:0[0-4]|10|[256]\d))\d{5}|[2-7]\d{6}`, // GA
    '243': String.raw`88\d{5}|(?:8[0-79]|9[016-9])\d{7}`, // CD
    '246': String.raw`38\d{5}`, // IO
    '248': String.raw`2[125-8]\d{5}`, // SC
    '252': String.raw`(?:(?:15|(?:3[59]|4[89]|6\d|7[0-35-9]|8[08])\d|9(?:0\d|[2-9]))\d|2(?:4\d|8))\d{5}|(?:[67]\d\d|904)\d{5}`, // SO
    '269': String.raw`[34]\d{6}`, // KM
    '27': String.raw`(?:1(?:3492[0-25]|4495[0235]|549(?:20|5[01]))|4[34]492[01])\d{3}|8[1-4]\d{3,7}|(?:2[27]|47|54)4950\d{3}|(?:1(?:049[2-4]|9[12]\d\d)|(?:50[0-2]|[67]\d\d)\d\d|8(?:5\d{3}|7(?:08[67]|158|28[5-9]|310)))\d{4}|(?:1[6-8]|28|3[2-69]|4[025689]|5[36-8])4920\d{3}|(?:12|[2-5]1)492\d{4}`, // ZA
    '291': String.raw`(?:17[1-3]|7\d\d)\d{4}`, // ER
    '297': String.raw`(?:290|5[69]\d|6(?:[03]0|22|4[0-2]|[69]\d)|7(?:[34]\d|7[07])|9(?:6[45]|9[4-8]))\d{4}`, // AW
    '354': String.raw`(?:38[589]\d\d|6(?:1[1-8]|2[0-6]|3[026-9]|4[014679]|5[0159]|6[0-69]|70|8[06-8]|9\d)|7(?:5[057]|[6-9]\d)|8(?:2[0-59]|[3-69]\d|8[238]))\d{4}`, // IS
    '358': String.raw`(?:4[0-8]|50)\d{4,8}`, // FI / AX
    '372': String.raw`(?:5\d{5}|8(?:1(?:0(?:0(?:00|[178]\d)|[3-9]\d\d)|(?:1(?:0[2-6]|1\d)|[2-79]\d\d)\d)|2(?:0(?:0(?:00|4\d)|[1-7]\d\d)|(?:(?:[124-69]\d|3[5-9])\d|7(?:[0-79]\d|8[013-9])|8(?:[2-6]\d|7[01]))\d)|[349]\d{4}))\d\d|5(?:(?:[02]\d|5[0-478])\d|1(?:[0-8]\d|95)|4[67]0|6(?:4[0-4]|5[1-589]))\d{3}`, // EE
    '423': String.raw`(?:6(?:(?:4[5-9]|5\d)\d|6(?:[024-68]\d|1[01]|3[7-9]|7[02]))\d|7(?:[37-9]\d|42|56))\d{4}`, // LI
    '43': String.raw`6(?:485|(?:5[0-3579]|6[013-9]|[7-9]\d)\d)\d{3,9}`, // AT
    '45': String.raw`(?:2[6-8]|6[78]|96)\d{6}|(?:2[0-59]|3[0-689]|[457]\d|6[0-69]|8[126-9]|9[1-47-9])[1-9]\d{5}`, // DK
    '47': String.raw`45(?:[0-24-9]\d|3[0-57-9])\d{4}|(?:4[016-8]|9\d)\d{6}`, // NO / SJ
    '501': String.raw`6[0-35-7]\d{5}`, // BZ
    '507': String.raw`(?:1[16]1|21[89]|6\d{3}|8(?:1[01]|7[23]))\d{4}`, // PA
    '53': String.raw`(?:5\d|6[2-4])\d{6}`, // CU
    '592': String.raw`(?:6\d\d|7(?:[0-6]\d|7[089]|8[016-9]))\d{4}`, // GY
    '597': String.raw`(?:6[08]|7[1-79]|8[1-9])\d{5}`, // SR
    '599': String.raw`(?:31(?:8[14-8]|9[14578])|416[14-9]|7(?:0[01]|7[07]|8\d|9[056])\d)\d{3}|953[01]\d{4}|9(?:5[12467]|6[5-9])\d{5}`, // BQ | CW
    '64': String.raw`2(?:[0-27-9]\d|6)\d{6,7}|2(?:1\d|75)\d{5}`, // NZ
    '65': String.raw`80[1-9]\d{5}|(?:8[1-9]|9[0-8])\d{6}`, // SG
    '673': String.raw`(?:22[89]|[78]\d\d)\d{4}`, // BN
    '674': String.raw`(?:222|55[3-9]|666|777|8\d\d|999)\d{4}`, // NR
    '676': String.raw`(?:5(?:4[0-5]|5[4-6])|6(?:[09]\d|3[02]|8[15-9])|(?:7\d|8[46-9])\d|999)\d{4}`, // TO
    '677': String.raw`(?:48|99[0-8]\d)\d{3}|(?:6[89]|7[1-9]|8[4-9]|9[0-8])\d{5}`, // SB
    '678': String.raw`(?:[58]\d|7[0-7])\d{5}`, // VU
    '679': String.raw`(?:[279]\d|45|5[01568]|8[034679])\d{5}`, // FJ
    '680': String.raw`(?:(?:46|83)[0-5]|(?:6[2-4689]|78)0)\d{4}|(?:45|77|88)\d{5}`, // PW
    '683': String.raw`(?:[56]|888[1-9])\d{3}`, // NU
    '685': String.raw`(?:7[1-35-8]|8(?:[3-7]|9\d{3}))\d{5}`, // WS
    '688': String.raw`(?:7[01]\d|90)\d{4}`, // TV
    '690': String.raw`7[2-4]\d{2,5}`, // TK
    '691': String.raw`31(?:00[67]|208|309)\d\d|(?:3(?:[2357]0[1-9]|602|804|905)|(?:820|9[2-7]\d)\d)\d{3}`, // FM
    '692': String.raw`(?:(?:23|54)5|329|45[35-8])\d{4}`, // MH
    '95': String.raw`(?:17[01]|9(?:2(?:[0-4]|[56]\d\d)|(?:3(?:[0-36]|4\d)|(?:6\d|8[89]|9[4-8])\d|7(?:3|40|[5-9]\d))\d|4(?:(?:[0245]\d|[1379])\d|88)|5[0-6])\d)\d{4}|9[69]1\d{6}|9(?:[68]\d|9[089])\d{5}`, // MM
    '960': String.raw`(?:46[46]|[79]\d\d)\d{4}`, // MV
    '961': String.raw`(?:(?:3|81)\d|7(?:[01]\d|6[013-9]|8[7-9]|9[0-4]))\d{5}`, // LB
};
const TEN_DIGIT_CODES = Object.keys(TEN_DIGIT_MOBILE_PATTERNS);
const TEN_DIGIT_MOBILE = Object.fromEntries(Object.entries(TEN_DIGIT_MOBILE_PATTERNS).map(([code, p]) => [code, new RegExp(`^(?:${p})$`)]));

// The code of `codes` that `digits` begin with, or null (calling codes never begin with one another).
const leadingCode = (digits, codes) => codes.find((code) => digits.startsWith(code)) ?? null;

// FA-L6: international digits ("+" left out) without one trunk 0 typed after a TRUNK_ZERO_CODES code
// (WhatsappNumber::withoutTrunkZero()).
function withoutTrunkZero(digits) {
    const code = leadingCode(digits, TRUNK_ZERO_CODES);
    return code !== null && digits[code.length] === '0' ? code + digits.slice(code.length + 1) : digits;
}

// FA-M1 (correction M1): 10 digits ("+" left out) that are a real mobile number of another country - the digits after
// the code match its TEN_DIGIT_MOBILE_PATTERNS pattern in full (WhatsappNumber::isTenDigitCountryNumber()).
function isTenDigitCountryNumber(digits) {
    if (digits.length !== 10) return false;
    const code = leadingCode(digits, TEN_DIGIT_CODES);
    return code !== null && TEN_DIGIT_MOBILE[code].test(digits.slice(code.length));
}

// Correction H1: "+" and 10 digits that are not a real mobile number of another country - a 10-digit Indian number
// saved before CU-H1 without +91 (WhatsappNumber::isOldIndianNumber()): it keeps every digit and links to India.
const isOldIndianNumber = (digits) => digits.length === 10 && !isTenDigitCountryNumber(digits);

// Customers audit CU-H1: the digits after +91 without a leading trunk 0 or a repeated country code. Indian numbers have
// 10 digits, so only a longer number is shortened: by a leading "0", or by "91" followed by at least 10 digits
// (91987 65432 stays). Same rule as Customer::indianNationalNumber().
function indianNationalNumber(national) {
    let rest = national;
    while (rest.length > 10) {
        if (rest.startsWith('0')) rest = rest.slice(1);
        else if (rest.length >= 12 && rest.startsWith(DEFAULT_COUNTRY_CODE)) rest = rest.slice(2);
        else break;
    }
    return rest;
}

/**
 * Customers audit CU-H1: the number exactly as the server stores it - the forms' copy of Customer::normalizeWhatsapp()
 * (app/Models/Customer.php); keep the two in step (tests/fixtures/whatsapp_normalization.json checks both).
 *  - a number with "+" keeps its country code; a number without one is an Indian number (+91);
 *  - an Indian number loses a trunk 0 or the country code typed again ("09876543210", "+91 91...", "0091...");
 *  - Phase A (FA-L6): another country's number loses one trunk 0 after a TRUNK_ZERO_CODES code ("+44 07911 123456");
 *  - correction H1: except an old Indian number ("+" and 10 digits, not another country's mobile): every digit kept.
 * Returns '' when there are no digits.
 */
export function normalizeWhatsapp(value) {
    const raw = String(value ?? '').trim();
    const digits = raw.replace(/\D/g, '');
    if (!digits) return '';

    let international = raw.startsWith('+') ? digits : DEFAULT_COUNTRY_CODE + digits;
    if (international.startsWith(DEFAULT_COUNTRY_CODE)) {
        international = DEFAULT_COUNTRY_CODE + indianNationalNumber(international.slice(2));
    } else if (!isOldIndianNumber(international)) {
        international = withoutTrunkZero(international);
    }
    return `+${international}`;
}

// The digits of a WhatsApp link (wa.me/<digits>) for a stored customer number - or a phone typed anywhere (an owner's
// phone, which may have no "+").
// Phase A (FA-M1): a number with "+" keeps its own country code: "+" and 10 digits used to be read as a 10-digit Indian
// number whatever the code, so a Singapore customer's link went to an Indian number. It is now read as Indian only when
// it is not a real number of its code's country (a number saved before CU-H1 without +91, e.g. "+9876543210"); a trunk
// 0 kept after the code (saved before FA-L6) is dropped. A number without "+" keeps the existing rules.
export function normalizePhone(input) {
    const raw = String(input || '').trim();
    const digits = raw.replace(/\D/g, '');
    if (!digits) return '';
    const international = raw.startsWith('+');
    // 10-digit numbers → assume India (FA-M1: unless "+" and a real mobile number of its country - correction M1: by
    // its mobile pattern; with "+" this is isOldIndianNumber(), the rule normalizeWhatsapp keeps every digit for)
    if (digits.length === 10 && !(international && isTenDigitCountryNumber(digits))) return DEFAULT_COUNTRY_CODE + digits;
    // Numbers starting with 0 (local format) → strip leading 0 and prepend
    if (digits.length === 11 && digits.startsWith('0')) return DEFAULT_COUNTRY_CODE + digits.slice(1);
    // CU-H1: a +91 number saved before the fix with a trunk 0 or the country code typed twice gets the right link
    if (digits.startsWith(DEFAULT_COUNTRY_CODE)) return DEFAULT_COUNTRY_CODE + indianNationalNumber(digits.slice(2));
    // FA-L6: "+44 0 7911 ..." saved before FA-L6 -> the number without the trunk 0
    return international ? withoutTrunkZero(digits) : digits;
}

export function waLink(phone, text = '') {
    const number = normalizePhone(phone);
    if (!number) return '#';
    const encoded = text ? `?text=${encodeURIComponent(text)}` : '';
    return `https://wa.me/${number}${encoded}`;
}
