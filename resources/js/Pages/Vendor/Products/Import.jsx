import { useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import Button from '@/Components/Button';
import { ArrowLeft, Download, Upload, FileText, AlertCircle, CheckCircle } from 'lucide-react';

export default function ProductsImport() {
    const url = useStorePath();
    const { flash } = usePage().props;
    const inputRef = useRef(null);
    const [file, setFile] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState(null);

    const importErrors = flash?.importErrors || [];
    const successMsg = flash?.success;

    function submit(e) {
        e.preventDefault();
        if (!file) return;
        setError(null);
        setUploading(true);
        router.post(url('/products/import'), { file }, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setFile(null);
                if (inputRef.current) inputRef.current.value = '';
            },
            onError: (errs) => {
                setError(errs.file || 'Import failed.');
            },
            onFinish: () => setUploading(false),
        });
    }

    return (
        <VendorLayout title="Import Products">
            <Head title="Import Products" />

            <div className="max-w-3xl space-y-5">
                <Link href={url('/products')} className="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700 transition">
                    <ArrowLeft className="h-4 w-4" /> Back to Products
                </Link>

                <Card>
                    <CardHeader
                        title="Bulk Import Products"
                        subtitle="Upload a CSV with simple and variable products. Download the sample below to see the expected format."
                    />

                    <div className="space-y-4">
                        {/* Sample download */}
                        <div className="rounded-lg border border-blue-200 bg-blue-50/40 p-4 flex items-center justify-between gap-3">
                            <div className="flex items-start gap-3">
                                <FileText className="h-5 w-5 text-blue-600 mt-0.5" />
                                <div>
                                    <p className="text-sm font-semibold text-gray-900">Sample CSV</p>
                                    <p className="text-xs text-gray-600 mt-0.5">Includes 2 simple products + 1 variable product with 3 variants. Open in Excel or Sheets, replace with your data, and upload.</p>
                                </div>
                            </div>
                            <a
                                href={url('/products/sample-csv')}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-blue-300 bg-white px-3 py-2 text-sm font-medium text-blue-700 hover:bg-blue-50 transition whitespace-nowrap"
                            >
                                <Download className="h-4 w-4" /> Download Sample
                            </a>
                        </div>

                        {/* Upload form */}
                        <form onSubmit={submit} className="space-y-3">
                            <input
                                ref={inputRef}
                                type="file"
                                accept=".csv,text/csv"
                                className="hidden"
                                onChange={(e) => setFile(e.target.files?.[0] || null)}
                            />
                            <div className="flex items-center gap-3">
                                <Button type="button" variant="outline" onClick={() => inputRef.current?.click()}>
                                    <Upload className="h-4 w-4" /> Choose CSV file
                                </Button>
                                {file && <span className="text-sm text-gray-700 truncate">{file.name}</span>}
                                <Button type="submit" loading={uploading} disabled={!file}>
                                    Import
                                </Button>
                            </div>
                            {error && <p className="text-sm text-red-600">{error}</p>}
                        </form>

                        {/* Result */}
                        {successMsg && (
                            <div className="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-800 flex items-start gap-2">
                                <CheckCircle className="h-4 w-4 mt-0.5 flex-shrink-0" />
                                <span>{successMsg}</span>
                            </div>
                        )}
                        {importErrors.length > 0 && (
                            <div className="rounded-lg bg-amber-50 border border-amber-200 px-4 py-3">
                                <p className="text-sm font-semibold text-amber-900 mb-2 flex items-center gap-2">
                                    <AlertCircle className="h-4 w-4" /> Issues during import ({importErrors.length})
                                </p>
                                <ul className="space-y-1 text-xs text-amber-900">
                                    {importErrors.map((err, i) => (
                                        <li key={i}>• {err}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                </Card>

                {/* Format reference */}
                <Card>
                    <CardHeader title="CSV Format Reference" />
                    <div className="text-sm text-gray-700 space-y-3">
                        <div>
                            <p className="font-semibold mb-1">Required columns:</p>
                            <p className="text-xs text-gray-600"><code className="bg-gray-100 px-1 rounded">type</code> · <code className="bg-gray-100 px-1 rounded">name</code> · <code className="bg-gray-100 px-1 rounded">sku</code></p>
                            <p className="text-xs text-gray-500 mt-1">Column names may use any letter case (<code className="bg-gray-100 px-1 rounded">SKU</code>, <code className="bg-gray-100 px-1 rounded">Type</code>), except <code className="bg-gray-100 px-1 rounded">tax_rate</code>, which must be written exactly like that.</p>
                        </div>
                        <div>
                            <p className="font-semibold mb-1">Optional columns (leave out any you don't need):</p>
                            <p className="text-xs text-gray-600">
                                <code className="bg-gray-100 px-1 rounded">barcode</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">category</code> (auto-created) ·{' '}
                                <code className="bg-gray-100 px-1 rounded">description</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">cost_price</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">selling_price</code> (simple only) ·{' '}
                                <code className="bg-gray-100 px-1 rounded">tax_rate</code> (GST %, see below) ·{' '}
                                <code className="bg-gray-100 px-1 rounded">stock_qty</code> (simple only) ·{' '}
                                <code className="bg-gray-100 px-1 rounded">low_stock_threshold</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">status</code> (active/draft, default active)
                            </p>
                        </div>
                        <div>
                            <p className="font-semibold mb-1">Variant columns (for type=variable):</p>
                            <p className="text-xs text-gray-600">
                                <code className="bg-gray-100 px-1 rounded">variant_attributes</code> e.g. <code className="bg-gray-100 px-1 rounded">Color:Red|Size:M</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_sku</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_barcode</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_cost</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_price</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_stock</code> ·{' '}
                                <code className="bg-gray-100 px-1 rounded">variant_low_stock_threshold</code>
                            </p>
                        </div>
                        <div className="rounded-lg bg-gray-50 border border-gray-200 p-3">
                            <p className="text-xs font-semibold text-gray-700 mb-1">How variable products work:</p>
                            <p className="text-xs text-gray-600">
                                Add <strong>one row per variant</strong>, all sharing the same <code className="bg-white px-1 rounded">sku</code>, <code className="bg-white px-1 rounded">name</code>, and <code className="bg-white px-1 rounded">category</code>. Each row's <code className="bg-white px-1 rounded">variant_attributes</code> defines that variant's attributes (Color, Size, etc.).
                            </p>
                            <ul className="text-xs text-gray-600 space-y-1 list-disc pl-4 mt-2">
                                <li>Each row needs <code className="bg-white px-1 rounded">variant_attributes</code>, <code className="bg-white px-1 rounded">variant_price</code> and <code className="bg-white px-1 rounded">variant_stock</code>. A row with a problem (missing or invalid price, badly written attributes, a repeated attribute, the same attributes as an earlier row, a variant SKU already in use) is skipped and listed under Issues; the other variants are still imported.</li>
                                <li><code className="bg-white px-1 rounded">variant_attributes</code> is written <code className="bg-white px-1 rounded">Key:Value|Key:Value</code>, every key once. <code className="bg-white px-1 rounded">Size:M|Color:Red</code> and <code className="bg-white px-1 rounded">color:red|size:m</code> count as the same variant.</li>
                                <li>If no row is valid, the product is not created at all (no category either) and you can import it again after fixing the file.</li>
                                <li>The product's details (name, category, description, cost_price, barcode, status) come from its first row; a later row that differs is listed under Issues.</li>
                            </ul>
                        </div>
                        <div className="rounded-lg bg-gray-50 border border-gray-200 p-3">
                            <p className="text-xs font-semibold text-gray-700 mb-1">Numbers, limits and status:</p>
                            <ul className="text-xs text-gray-600 space-y-1 list-disc pl-4">
                                <li>Write numbers with digits, optionally with comma separators: <code className="bg-white px-1 rounded">1200</code>, <code className="bg-white px-1 rounded">1,200</code>, <code className="bg-white px-1 rounded">1,00,000</code>, <code className="bg-white px-1 rounded">1,499.50</code>. No minus signs, currency symbols (<code className="bg-white px-1 rounded">₹</code>, <code className="bg-white px-1 rounded">Rs</code>) or spaces. Prices with more than 2 decimals are rounded.</li>
                                <li>Stock and low-stock values are whole numbers: <code className="bg-white px-1 rounded">5</code>, not <code className="bg-white px-1 rounded">5.0</code> or <code className="bg-white px-1 rounded">5.7</code>.</li>
                                <li>An invalid number is imported as blank (stock as 0) and listed under Issues; the product is still imported. An invalid <code className="bg-white px-1 rounded">variant_price</code> skips that variant instead.</li>
                                <li>An invalid <code className="bg-white px-1 rounded">selling_price</code> on a simple product imports it as <strong>Draft</strong> with no selling price. Enter a valid selling price and make the product Active before selling it.</li>
                                <li><code className="bg-white px-1 rounded">sku</code> and <code className="bg-white px-1 rounded">variant_sku</code>: at most 100 characters (longer ones are skipped). Barcodes: at most 100 characters (longer ones are left out). <code className="bg-white px-1 rounded">name</code> and <code className="bg-white px-1 rounded">category</code>: at most 255 characters. Nothing is ever cut short.</li>
                                <li><code className="bg-white px-1 rounded">status</code> is <code className="bg-white px-1 rounded">active</code> or <code className="bg-white px-1 rounded">draft</code> in any letter case (blank = active); any other value skips the product.</li>
                            </ul>
                        </div>
                        <div className="rounded-lg bg-gray-50 border border-gray-200 p-3">
                            <p className="text-xs font-semibold text-gray-700 mb-1">File format:</p>
                            <ul className="text-xs text-gray-600 space-y-1 list-disc pl-4">
                                <li>Save as <strong>CSV UTF-8 (Comma delimited)</strong>. Files that use semicolons (;) between columns, or are not UTF-8, are refused.</li>
                                <li>Each column may appear only once. Columns the import doesn't know are ignored and listed under Issues.</li>
                                <li>Keep every value inside the header's columns, and put quotes around values that contain commas or line breaks. A row with extra values, or with an unclosed quote, is skipped.</li>
                            </ul>
                        </div>
                        <div className="rounded-lg bg-gray-50 border border-gray-200 p-3">
                            <p className="text-xs font-semibold text-gray-700 mb-1">GST and prices:</p>
                            <ul className="text-xs text-gray-600 space-y-1 list-disc pl-4">
                                <li>
                                    <code className="bg-white px-1 rounded">tax_rate</code> is the product's GST %, 0–100, decimals allowed. <code className="bg-white px-1 rounded">18</code>, <code className="bg-white px-1 rounded">18%</code> and <code className="bg-white px-1 rounded">18 %</code> all mean 18%; <code className="bg-white px-1 rounded">.5</code> or <code className="bg-white px-1 rounded">0.5</code> means 0.5%; <code className="bg-white px-1 rounded">0.18</code> means 0.18% (not 18%). Blank (or no <code className="bg-white px-1 rounded">tax_rate</code> column) = 0%.
                                </li>
                                <li>
                                    Every row of a variable product must have the same <code className="bg-white px-1 rounded">tax_rate</code> (blank counts as 0%); otherwise the whole product is skipped. All its variants use that rate.
                                </li>
                                <li>
                                    An invalid <code className="bg-white px-1 rounded">tax_rate</code> (e.g. <code className="bg-white px-1 rounded">abc</code>, <code className="bg-white px-1 rounded">150</code>, <code className="bg-white px-1 rounded">-5</code>, <code className="bg-white px-1 rounded">1e1</code>, <code className="bg-white px-1 rounded">5,5</code>) imports the product with 0% GST and is listed under Issues.
                                </li>
                                <li>
                                    <code className="bg-white px-1 rounded">cost_price</code> and <code className="bg-white px-1 rounded">variant_cost</code> are excluding GST.
                                </li>
                                <li>
                                    <code className="bg-white px-1 rounded">selling_price</code> and <code className="bg-white px-1 rounded">variant_price</code> are saved exactly as entered. Whether they include GST is decided when you sell, by the store's <strong>Prices include tax</strong> setting.
                                </li>
                            </ul>
                        </div>
                        <div className="rounded-lg bg-gray-50 border border-gray-200 p-3">
                            <p className="text-xs font-semibold text-gray-700 mb-1">Duplicate SKUs:</p>
                            <p className="text-xs text-gray-600">
                                If a product with the same SKU already exists in this store, the import will skip it (and report it in the issues list). Delete or rename the existing product if you want to re-import.
                            </p>
                        </div>
                    </div>
                </Card>
            </div>
        </VendorLayout>
    );
}
