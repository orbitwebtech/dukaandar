import { Image as ImageIcon } from 'lucide-react';

/**
 * A product's Main Image as a small square thumbnail (P5). `src` is the server's URL - the thumbnail, or the
 * original when there is no thumbnail - or null/empty, which shows the placeholder.
 * Sizes used: 40 px in lists and pickers, 32 px in Order lines.
 */
export default function ProductThumb({ src, alt = '', size = 40, className = '' }) {
    const box = { width: size, height: size };

    if (!src) {
        return (
            <span
                className={`inline-flex shrink-0 items-center justify-center rounded-md bg-gray-100 text-gray-300 ring-1 ring-inset ring-gray-200 ${className}`}
                style={box}
                aria-hidden="true"
                data-product-thumb-placeholder
            >
                <ImageIcon style={{ width: Math.round(size * 0.5), height: Math.round(size * 0.5) }} />
            </span>
        );
    }

    return (
        <img
            src={src}
            alt={alt}
            loading="lazy"
            className={`shrink-0 rounded-md bg-gray-100 object-cover ring-1 ring-inset ring-gray-200 ${className}`}
            style={box}
            data-product-thumb
        />
    );
}

/** A picker option: the product's Main Image (40 px) and its label text (used by the Order form's product picker). */
export function ThumbLabel({ src, label }) {
    return (
        <div className="flex items-center gap-2" data-thumb-label>
            <ProductThumb src={src} size={40} />
            <span className="min-w-0 truncate">{label}</span>
        </div>
    );
}
