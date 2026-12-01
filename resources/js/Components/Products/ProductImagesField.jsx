import { useEffect, useRef, useState } from 'react';
import { ChevronLeft, ChevronRight, ImagePlus, Star, X } from 'lucide-react';
import { ACCEPT_ATTRIBUTE, HELP_TEXT, MAX_IMAGES, addFiles, makeMain, move, remove } from '@/lib/productImages';

const makePreview = (file) => (typeof URL !== 'undefined' && URL.createObjectURL ? URL.createObjectURL(file) : null);
const releasePreview = (item) => {
    if (item?.kind === 'new' && item.url && typeof URL !== 'undefined' && URL.revokeObjectURL) URL.revokeObjectURL(item.url);
};

function ToolButton({ label, onClick, children, ...rest }) {
    return (
        <button
            type="button"
            onClick={onClick}
            title={label}
            aria-label={label}
            className="inline-flex h-7 w-7 items-center justify-center rounded-md bg-white/90 text-gray-700 shadow-sm ring-1 ring-gray-200 hover:bg-white hover:text-primary-600"
            {...rest}
        >
            {children}
        </button>
    );
}

/**
 * Images card body of the product form (P5). Controlled: the form owns `items` (Main Image first) and `removed`
 * (saved paths the user removed); every change calls onChange({ items, removed }). New files are checked in the
 * browser (type, 2 MB, 5 images, 6 MB per save) and previewed before saving; the server checks everything again.
 */
export default function ProductImagesField({ items, removed, onChange, errors = [], disabled = false }) {
    const input = useRef(null);
    const [clientErrors, setClientErrors] = useState([]);
    const latest = useRef(items);
    latest.current = items;

    // previews of files never saved are released when the form goes away
    useEffect(() => () => latest.current.forEach(releasePreview), []);

    const pick = (files) => {
        const result = addFiles(items, files, makePreview);
        setClientErrors(result.errors);
        if (result.added.length > 0) onChange({ items: result.items, removed });
        if (input.current) input.current.value = ''; // the same file can be picked again
    };

    const drop = (key) => {
        const result = remove(items, removed, key);
        releasePreview(result.dropped);
        setClientErrors([]);
        onChange({ items: result.items, removed: result.removed });
    };

    const messages = [...clientErrors, ...errors];

    return (
        <div data-product-images-field>
            <div className="grid grid-cols-3 gap-3 sm:grid-cols-5">
                {items.map((item, i) => (
                    <div
                        key={item.key}
                        className={`group relative aspect-square overflow-hidden rounded-xl bg-gray-50 ${i === 0 ? 'ring-2 ring-primary-500' : 'ring-1 ring-gray-200'}`}
                        data-image-tile={item.kind === 'saved' ? item.path : `new:${item.file?.name || ''}`}
                        data-image-kind={item.kind}
                    >
                        {item.thumb || item.url
                            ? <img src={item.thumb || item.url} alt="" className="h-full w-full object-cover" />
                            : <div className="h-full w-full" />}
                        {(i === 0 || item.kind === 'new') && (
                            <div className="absolute left-1.5 top-1.5 flex flex-col items-start gap-1">
                                {i === 0 && (
                                    <span className="rounded-full bg-primary-600 px-2 py-0.5 text-[10px] font-semibold text-white shadow" data-image-main-badge>
                                        Main image
                                    </span>
                                )}
                                {item.kind === 'new' && (
                                    <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-800 shadow-sm">
                                        Not saved yet
                                    </span>
                                )}
                            </div>
                        )}
                        {!disabled && (
                            <div className="absolute inset-x-0 bottom-0 flex items-center justify-center gap-1 bg-gradient-to-t from-black/40 to-transparent p-1.5 pt-4">
                                {i > 0 && (
                                    <ToolButton label="Make this the main image" onClick={() => onChange({ items: makeMain(items, item.key), removed })} data-image-make-main>
                                        <Star className="h-3.5 w-3.5" />
                                    </ToolButton>
                                )}
                                {i > 0 && (
                                    <ToolButton label="Move left" onClick={() => onChange({ items: move(items, item.key, -1), removed })} data-image-left>
                                        <ChevronLeft className="h-4 w-4" />
                                    </ToolButton>
                                )}
                                {i < items.length - 1 && (
                                    <ToolButton label="Move right" onClick={() => onChange({ items: move(items, item.key, 1), removed })} data-image-right>
                                        <ChevronRight className="h-4 w-4" />
                                    </ToolButton>
                                )}
                                <ToolButton label="Remove this image" onClick={() => drop(item.key)} data-image-remove>
                                    <X className="h-4 w-4" />
                                </ToolButton>
                            </div>
                        )}
                    </div>
                ))}

                {items.length < MAX_IMAGES && !disabled && (
                    <button
                        type="button"
                        onClick={() => input.current?.click()}
                        className="flex aspect-square flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-gray-300 text-gray-500 transition hover:border-primary-400 hover:text-primary-600"
                        data-images-add
                    >
                        <ImagePlus className="h-6 w-6" />
                        <span className="text-xs font-medium">Add images</span>
                    </button>
                )}
            </div>

            <input
                ref={input}
                type="file"
                accept={ACCEPT_ATTRIBUTE}
                multiple
                className="hidden"
                onChange={(e) => pick(e.target.files)}
                data-images-input
            />

            <p className="mt-3 text-xs text-gray-500">
                {HELP_TEXT} <span className="font-medium text-gray-600" data-images-count>{items.length} / {MAX_IMAGES}</span>
            </p>
            {messages.length > 0 && (
                <ul className="mt-2 space-y-1" data-images-errors>
                    {messages.map((m, i) => <li key={i} className="text-sm text-danger-500">{m}</li>)}
                </ul>
            )}
        </div>
    );
}
