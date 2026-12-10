import { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath } from '@/lib/storePath';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import Button from '@/Components/Button';
import SearchableSelect from '@/Components/SearchableSelect';
import PhoneInput from '@/Components/PhoneInput';
import { splitPhone, combinePhone } from '@/lib/countryCodes';
import { dateOnly, localToday } from '@/lib/dates';
import { CUSTOMER_SIZES, NOTES_MAX_LENGTH, EARLIEST_DATE, sizePreferences } from '@/lib/customerForm';

const SIZE_OPTIONS = CUSTOMER_SIZES.map((size) => ({ value: size, label: size }));

export default function CustomerForm({ customer = null, today = null }) {
    const url = useStorePath();
    const isEdit = !!customer;
    const title = isEdit ? 'Edit Customer' : 'Add Customer';

    const { data, setData, post, put, processing, errors } = useForm({
        name: customer?.name || '',
        whatsapp: customer?.whatsapp || '',
        city: customer?.city || '',
        address: customer?.address || '',
        // Orders M11: the stored day exactly as sent ('Y-m-d'), read as text
        birthdate: dateOnly(customer?.birthdate),
        anniversary: dateOnly(customer?.anniversary),
        size_pref: sizePreferences(customer?.size_pref), // Phase A (FA-L2): known sizes only - never crashes on other stored data
        notes: customer?.notes || '',
    });

    // Phase A (FA-L3): the date pickers offer 1900-01-01 to the shop's today (sent by the server; the browser's day only
    // as a fallback) - the server checks the same range
    const maxDate = today || localToday();

    // Split the stored number into a country code + national number for editing.
    const initialPhone = splitPhone(customer?.whatsapp);
    const [dial, setDial] = useState(initialPhone.dial);
    const [national, setNational] = useState(initialPhone.national);

    const handlePhoneChange = (nextDial, nextNational) => {
        setDial(nextDial);
        setNational(nextNational);
        setData('whatsapp', combinePhone(nextDial, nextNational));
    };

    const selectedSizes = SIZE_OPTIONS.filter((o) => data.size_pref.includes(o.value));

    const handleSizeChange = (selected) => {
        setData('size_pref', selected ? selected.map((s) => s.value) : []);
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        if (isEdit) {
            put(url(`/customers/${customer.id}`));
        } else {
            post(url('/customers'));
        }
    };

    return (
        <VendorLayout title={title}>
            <Head title={title} />

            <div className="max-w-2xl">
                <div className="bg-white rounded-xl border border-gray-200 shadow-sm p-6">
                    <form onSubmit={handleSubmit} className="space-y-5">
                        {/* Name */}
                        <div>
                            <Label htmlFor="name" required>Name</Label>
                            <TextInput
                                id="name"
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                placeholder="Customer name"
                                error={errors.name}
                                autoFocus
                            />
                        </div>

                        {/* WhatsApp */}
                        <div>
                            <Label htmlFor="whatsapp" required>WhatsApp Number</Label>
                            <PhoneInput
                                id="whatsapp"
                                dial={dial}
                                number={national}
                                onChange={handlePhoneChange}
                                error={errors.whatsapp}
                            />
                        </div>

                        {/* City */}
                        <div>
                            <Label htmlFor="city">City</Label>
                            <TextInput
                                id="city"
                                type="text"
                                value={data.city}
                                onChange={(e) => setData('city', e.target.value)}
                                placeholder="e.g. Mumbai"
                                error={errors.city}
                            />
                        </div>

                        {/* Address */}
                        <div>
                            <Label htmlFor="address">Address</Label>
                            <textarea
                                id="address"
                                value={data.address}
                                onChange={(e) => setData('address', e.target.value)}
                                rows={2}
                                placeholder="Flat / building / street, area"
                                className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                            />
                            {errors.address && <p className="mt-1 text-sm text-red-500">{errors.address}</p>}
                            <p className="mt-1 text-xs text-gray-400">Used on delivery labels and invoices.</p>
                        </div>

                        {/* Birthdate & Anniversary */}
                        <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                            <div>
                                <Label htmlFor="birthdate">Birthdate</Label>
                                <TextInput
                                    id="birthdate"
                                    type="date"
                                    min={EARLIEST_DATE}
                                    max={maxDate}
                                    value={data.birthdate}
                                    onChange={(e) => setData('birthdate', e.target.value)}
                                    error={errors.birthdate}
                                />
                            </div>
                            <div>
                                <Label htmlFor="anniversary">Anniversary</Label>
                                <TextInput
                                    id="anniversary"
                                    type="date"
                                    min={EARLIEST_DATE}
                                    max={maxDate}
                                    value={data.anniversary}
                                    onChange={(e) => setData('anniversary', e.target.value)}
                                    error={errors.anniversary}
                                />
                            </div>
                        </div>

                        {/* Size Preference */}
                        <div>
                            <Label>Size Preferences</Label>
                            <SearchableSelect
                                options={SIZE_OPTIONS}
                                value={selectedSizes}
                                onChange={handleSizeChange}
                                placeholder="Select sizes…"
                                isMulti
                                isClearable
                                error={errors.size_pref || Object.entries(errors).find(([key]) => key.startsWith('size_pref.'))?.[1] /* FA-L2: or one size's error */}
                            />
                        </div>

                        {/* Notes */}
                        <div>
                            <Label htmlFor="notes">Notes</Label>
                            <textarea
                                id="notes"
                                value={data.notes}
                                onChange={(e) => setData('notes', e.target.value)}
                                placeholder="Any notes about this customer…"
                                rows={3}
                                maxLength={NOTES_MAX_LENGTH /* CU-L4: the server's limit too */}
                                className={`w-full rounded-lg border px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition resize-none ${
                                    errors.notes ? 'border-danger-500' : 'border-gray-300'
                                }`}
                            />
                            {errors.notes && (
                                <p className="mt-1 text-sm text-danger-500">{errors.notes}</p>
                            )}
                        </div>

                        {/* Actions */}
                        <div className="flex items-center gap-3 pt-2">
                            <Button type="submit" variant="primary" loading={processing} disabled={processing}>
                                {isEdit ? 'Save Changes' : 'Add Customer'}
                            </Button>
                            <Button href={url('/customers')} variant="outline" type="button">
                                Cancel
                            </Button>
                        </div>
                    </form>
                </div>
            </div>
        </VendorLayout>
    );
}
