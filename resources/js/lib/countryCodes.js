// Country dial codes for the phone-number picker. Flag emoji is derived from the
// ISO-2 code at runtime, so each entry only needs name + iso2 + dial.

import { normalizeWhatsapp } from './whatsapp.js';

export const DEFAULT_DIAL = '+91'; // India

export const COUNTRIES = [
    { name: 'India', iso2: 'IN', dial: '+91' },
    { name: 'Afghanistan', iso2: 'AF', dial: '+93' },
    { name: 'Albania', iso2: 'AL', dial: '+355' },
    { name: 'Algeria', iso2: 'DZ', dial: '+213' },
    { name: 'Andorra', iso2: 'AD', dial: '+376' },
    { name: 'Angola', iso2: 'AO', dial: '+244' },
    { name: 'Argentina', iso2: 'AR', dial: '+54' },
    { name: 'Armenia', iso2: 'AM', dial: '+374' },
    { name: 'Aruba', iso2: 'AW', dial: '+297' },
    { name: 'Australia', iso2: 'AU', dial: '+61' },
    { name: 'Austria', iso2: 'AT', dial: '+43' },
    { name: 'Azerbaijan', iso2: 'AZ', dial: '+994' },
    { name: 'Bahamas', iso2: 'BS', dial: '+1242' },
    { name: 'Bahrain', iso2: 'BH', dial: '+973' },
    { name: 'Bangladesh', iso2: 'BD', dial: '+880' },
    { name: 'Barbados', iso2: 'BB', dial: '+1246' },
    { name: 'Belarus', iso2: 'BY', dial: '+375' },
    { name: 'Belgium', iso2: 'BE', dial: '+32' },
    { name: 'Belize', iso2: 'BZ', dial: '+501' },
    { name: 'Benin', iso2: 'BJ', dial: '+229' },
    { name: 'Bhutan', iso2: 'BT', dial: '+975' },
    { name: 'Bolivia', iso2: 'BO', dial: '+591' },
    { name: 'Bosnia and Herzegovina', iso2: 'BA', dial: '+387' },
    { name: 'Botswana', iso2: 'BW', dial: '+267' },
    { name: 'Brazil', iso2: 'BR', dial: '+55' },
    { name: 'Brunei', iso2: 'BN', dial: '+673' },
    { name: 'Bulgaria', iso2: 'BG', dial: '+359' },
    { name: 'Burkina Faso', iso2: 'BF', dial: '+226' },
    { name: 'Burundi', iso2: 'BI', dial: '+257' },
    { name: 'Cambodia', iso2: 'KH', dial: '+855' },
    { name: 'Cameroon', iso2: 'CM', dial: '+237' },
    { name: 'Canada', iso2: 'CA', dial: '+1' },
    { name: 'Cape Verde', iso2: 'CV', dial: '+238' },
    { name: 'Central African Republic', iso2: 'CF', dial: '+236' },
    { name: 'Chad', iso2: 'TD', dial: '+235' },
    { name: 'Chile', iso2: 'CL', dial: '+56' },
    { name: 'China', iso2: 'CN', dial: '+86' },
    { name: 'Colombia', iso2: 'CO', dial: '+57' },
    { name: 'Comoros', iso2: 'KM', dial: '+269' },
    { name: 'Congo', iso2: 'CG', dial: '+242' },
    { name: 'Congo (DRC)', iso2: 'CD', dial: '+243' },
    { name: 'Costa Rica', iso2: 'CR', dial: '+506' },
    { name: "Côte d'Ivoire", iso2: 'CI', dial: '+225' },
    { name: 'Croatia', iso2: 'HR', dial: '+385' },
    { name: 'Cuba', iso2: 'CU', dial: '+53' },
    { name: 'Cyprus', iso2: 'CY', dial: '+357' },
    { name: 'Czechia', iso2: 'CZ', dial: '+420' },
    { name: 'Denmark', iso2: 'DK', dial: '+45' },
    { name: 'Djibouti', iso2: 'DJ', dial: '+253' },
    { name: 'Dominican Republic', iso2: 'DO', dial: '+1809' },
    { name: 'Ecuador', iso2: 'EC', dial: '+593' },
    { name: 'Egypt', iso2: 'EG', dial: '+20' },
    { name: 'El Salvador', iso2: 'SV', dial: '+503' },
    { name: 'Equatorial Guinea', iso2: 'GQ', dial: '+240' },
    { name: 'Eritrea', iso2: 'ER', dial: '+291' },
    { name: 'Estonia', iso2: 'EE', dial: '+372' },
    { name: 'Eswatini', iso2: 'SZ', dial: '+268' },
    { name: 'Ethiopia', iso2: 'ET', dial: '+251' },
    { name: 'Fiji', iso2: 'FJ', dial: '+679' },
    { name: 'Finland', iso2: 'FI', dial: '+358' },
    { name: 'France', iso2: 'FR', dial: '+33' },
    { name: 'Gabon', iso2: 'GA', dial: '+241' },
    { name: 'Gambia', iso2: 'GM', dial: '+220' },
    { name: 'Georgia', iso2: 'GE', dial: '+995' },
    { name: 'Germany', iso2: 'DE', dial: '+49' },
    { name: 'Ghana', iso2: 'GH', dial: '+233' },
    { name: 'Greece', iso2: 'GR', dial: '+30' },
    { name: 'Greenland', iso2: 'GL', dial: '+299' },
    { name: 'Guatemala', iso2: 'GT', dial: '+502' },
    { name: 'Guinea', iso2: 'GN', dial: '+224' },
    { name: 'Guyana', iso2: 'GY', dial: '+592' },
    { name: 'Haiti', iso2: 'HT', dial: '+509' },
    { name: 'Honduras', iso2: 'HN', dial: '+504' },
    { name: 'Hong Kong', iso2: 'HK', dial: '+852' },
    { name: 'Hungary', iso2: 'HU', dial: '+36' },
    { name: 'Iceland', iso2: 'IS', dial: '+354' },
    { name: 'Indonesia', iso2: 'ID', dial: '+62' },
    { name: 'Iran', iso2: 'IR', dial: '+98' },
    { name: 'Iraq', iso2: 'IQ', dial: '+964' },
    { name: 'Ireland', iso2: 'IE', dial: '+353' },
    { name: 'Israel', iso2: 'IL', dial: '+972' },
    { name: 'Italy', iso2: 'IT', dial: '+39' },
    { name: 'Jamaica', iso2: 'JM', dial: '+1876' },
    { name: 'Japan', iso2: 'JP', dial: '+81' },
    { name: 'Jordan', iso2: 'JO', dial: '+962' },
    { name: 'Kazakhstan', iso2: 'KZ', dial: '+7' },
    { name: 'Kenya', iso2: 'KE', dial: '+254' },
    { name: 'Kuwait', iso2: 'KW', dial: '+965' },
    { name: 'Kyrgyzstan', iso2: 'KG', dial: '+996' },
    { name: 'Laos', iso2: 'LA', dial: '+856' },
    { name: 'Latvia', iso2: 'LV', dial: '+371' },
    { name: 'Lebanon', iso2: 'LB', dial: '+961' },
    { name: 'Lesotho', iso2: 'LS', dial: '+266' },
    { name: 'Liberia', iso2: 'LR', dial: '+231' },
    { name: 'Libya', iso2: 'LY', dial: '+218' },
    { name: 'Liechtenstein', iso2: 'LI', dial: '+423' },
    { name: 'Lithuania', iso2: 'LT', dial: '+370' },
    { name: 'Luxembourg', iso2: 'LU', dial: '+352' },
    { name: 'Macau', iso2: 'MO', dial: '+853' },
    { name: 'Madagascar', iso2: 'MG', dial: '+261' },
    { name: 'Malawi', iso2: 'MW', dial: '+265' },
    { name: 'Malaysia', iso2: 'MY', dial: '+60' },
    { name: 'Maldives', iso2: 'MV', dial: '+960' },
    { name: 'Mali', iso2: 'ML', dial: '+223' },
    { name: 'Malta', iso2: 'MT', dial: '+356' },
    { name: 'Mauritania', iso2: 'MR', dial: '+222' },
    { name: 'Mauritius', iso2: 'MU', dial: '+230' },
    { name: 'Mexico', iso2: 'MX', dial: '+52' },
    { name: 'Moldova', iso2: 'MD', dial: '+373' },
    { name: 'Monaco', iso2: 'MC', dial: '+377' },
    { name: 'Mongolia', iso2: 'MN', dial: '+976' },
    { name: 'Montenegro', iso2: 'ME', dial: '+382' },
    { name: 'Morocco', iso2: 'MA', dial: '+212' },
    { name: 'Mozambique', iso2: 'MZ', dial: '+258' },
    { name: 'Myanmar', iso2: 'MM', dial: '+95' },
    { name: 'Namibia', iso2: 'NA', dial: '+264' },
    { name: 'Nepal', iso2: 'NP', dial: '+977' },
    { name: 'Netherlands', iso2: 'NL', dial: '+31' },
    { name: 'New Zealand', iso2: 'NZ', dial: '+64' },
    { name: 'Nicaragua', iso2: 'NI', dial: '+505' },
    { name: 'Niger', iso2: 'NE', dial: '+227' },
    { name: 'Nigeria', iso2: 'NG', dial: '+234' },
    { name: 'North Macedonia', iso2: 'MK', dial: '+389' },
    { name: 'Norway', iso2: 'NO', dial: '+47' },
    { name: 'Oman', iso2: 'OM', dial: '+968' },
    { name: 'Pakistan', iso2: 'PK', dial: '+92' },
    { name: 'Palestine', iso2: 'PS', dial: '+970' },
    { name: 'Panama', iso2: 'PA', dial: '+507' },
    { name: 'Papua New Guinea', iso2: 'PG', dial: '+675' },
    { name: 'Paraguay', iso2: 'PY', dial: '+595' },
    { name: 'Peru', iso2: 'PE', dial: '+51' },
    { name: 'Philippines', iso2: 'PH', dial: '+63' },
    { name: 'Poland', iso2: 'PL', dial: '+48' },
    { name: 'Portugal', iso2: 'PT', dial: '+351' },
    { name: 'Qatar', iso2: 'QA', dial: '+974' },
    { name: 'Romania', iso2: 'RO', dial: '+40' },
    { name: 'Russia', iso2: 'RU', dial: '+7' },
    { name: 'Rwanda', iso2: 'RW', dial: '+250' },
    { name: 'Saudi Arabia', iso2: 'SA', dial: '+966' },
    { name: 'Senegal', iso2: 'SN', dial: '+221' },
    { name: 'Serbia', iso2: 'RS', dial: '+381' },
    { name: 'Seychelles', iso2: 'SC', dial: '+248' },
    { name: 'Sierra Leone', iso2: 'SL', dial: '+232' },
    { name: 'Singapore', iso2: 'SG', dial: '+65' },
    { name: 'Slovakia', iso2: 'SK', dial: '+421' },
    { name: 'Slovenia', iso2: 'SI', dial: '+386' },
    { name: 'Somalia', iso2: 'SO', dial: '+252' },
    { name: 'South Africa', iso2: 'ZA', dial: '+27' },
    { name: 'South Korea', iso2: 'KR', dial: '+82' },
    { name: 'South Sudan', iso2: 'SS', dial: '+211' },
    { name: 'Spain', iso2: 'ES', dial: '+34' },
    { name: 'Sri Lanka', iso2: 'LK', dial: '+94' },
    { name: 'Sudan', iso2: 'SD', dial: '+249' },
    { name: 'Suriname', iso2: 'SR', dial: '+597' },
    { name: 'Sweden', iso2: 'SE', dial: '+46' },
    { name: 'Switzerland', iso2: 'CH', dial: '+41' },
    { name: 'Syria', iso2: 'SY', dial: '+963' },
    { name: 'Taiwan', iso2: 'TW', dial: '+886' },
    { name: 'Tajikistan', iso2: 'TJ', dial: '+992' },
    { name: 'Tanzania', iso2: 'TZ', dial: '+255' },
    { name: 'Thailand', iso2: 'TH', dial: '+66' },
    { name: 'Togo', iso2: 'TG', dial: '+228' },
    { name: 'Trinidad and Tobago', iso2: 'TT', dial: '+1868' },
    { name: 'Tunisia', iso2: 'TN', dial: '+216' },
    { name: 'Turkey', iso2: 'TR', dial: '+90' },
    { name: 'Turkmenistan', iso2: 'TM', dial: '+993' },
    { name: 'Uganda', iso2: 'UG', dial: '+256' },
    { name: 'Ukraine', iso2: 'UA', dial: '+380' },
    { name: 'United Arab Emirates', iso2: 'AE', dial: '+971' },
    { name: 'United Kingdom', iso2: 'GB', dial: '+44' },
    { name: 'United States', iso2: 'US', dial: '+1' },
    { name: 'Uruguay', iso2: 'UY', dial: '+598' },
    { name: 'Uzbekistan', iso2: 'UZ', dial: '+998' },
    { name: 'Venezuela', iso2: 'VE', dial: '+58' },
    { name: 'Vietnam', iso2: 'VN', dial: '+84' },
    { name: 'Yemen', iso2: 'YE', dial: '+967' },
    { name: 'Zambia', iso2: 'ZM', dial: '+260' },
    { name: 'Zimbabwe', iso2: 'ZW', dial: '+263' },
];

// Dial codes sorted longest-first so prefix matching picks the most specific code
// (e.g. +1242 Bahamas before +1 US).
const BY_DIAL_LENGTH = [...COUNTRIES].sort((a, b) => b.dial.length - a.dial.length);

export function flagEmoji(iso2) {
    if (!iso2 || iso2.length !== 2) return '🏳️';
    return iso2.toUpperCase().replace(/./g, (c) => String.fromCodePoint(127397 + c.charCodeAt(0)));
}

export function findByDial(dial) {
    return COUNTRIES.find((c) => c.dial === dial) || null;
}

// Split a stored number (e.g. "+919876543210") - or a number typed in the order form's customer search - into
// { dial, national }. Customers audit CU-H1: the value is first normalised exactly as the server stores it
// (normalizeWhatsapp), so a number without a country code is an Indian one - it used to be read as whichever country
// its first digits matched ("9876543210" as Iran +98, "7012345678" as +7) - and a +91 number saved before the fix with
// a trunk 0 or a repeated 91 is shown corrected.
// Falls back to the default dial when no country code is recognised.
export function splitPhone(value) {
    const number = normalizeWhatsapp(value);
    if (!number) return { dial: DEFAULT_DIAL, national: '' };

    const match = BY_DIAL_LENGTH.find((c) => number.startsWith(c.dial));
    if (match) {
        return { dial: match.dial, national: number.slice(match.dial.length) };
    }
    // No recognisable code: assume a local number under the default country.
    return { dial: DEFAULT_DIAL, national: number.slice(1) };
}

// Combine a dial code + national number into the canonical stored form (the server's Customer::normalizeWhatsapp).
// Returns '' when there's no national number, so "required" validation still fires.
// CU-H1: a full number typed or pasted with "+" in the number box ("+91 98765 43210", "+44 7911 123456") is used as it
// is instead of being put after the picked code, and for India a trunk 0 or the country code typed again is dropped
// ("09876543210", "91 9876543210" -> "+919876543210"). Other countries' numbers are unchanged.
export function combinePhone(dial, national) {
    const typed = String(national || '').trim();
    const nat = typed.replace(/[^\d]/g, '');
    if (!nat) return '';
    return normalizeWhatsapp(typed.startsWith('+') ? typed : `${dial}${nat}`);
}
