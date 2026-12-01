import { useState } from 'react';
import { Image as ImageIcon } from 'lucide-react';
import Card, { CardHeader } from '@/Components/Card';

/**
 * Product Details gallery (P5): every saved image, the Main Image first and marked, a large view of the chosen
 * one and a strip of thumbnails. `images` is the server's list ({ path, url, thumb, main }); empty shows the
 * placeholder. Shown for active and archived products alike.
 */
export default function ProductGallery({ images = [] }) {
    const list = images || [];
    const [index, setIndex] = useState(0);
    const current = list[Math.min(index, list.length - 1)] || null;

    return (
        <Card>
            <div data-product-gallery>
                <CardHeader
                    title="Images"
                    subtitle={list.length > 0 ? `${list.length} ${list.length === 1 ? 'image' : 'images'} · the first is the Main Image` : 'No images yet'}
                />
                {current === null ? (
                    <div className="flex h-40 flex-col items-center justify-center rounded-xl bg-gray-50 text-gray-400 ring-1 ring-inset ring-gray-200" data-product-gallery-empty>
                        <ImageIcon className="mb-2 h-8 w-8 opacity-60" />
                        <p className="text-sm">This product has no images.</p>
                    </div>
                ) : (
                    <div className="flex flex-col gap-4 sm:flex-row">
                        <div className="relative flex aspect-square w-full items-center justify-center overflow-hidden rounded-xl bg-gray-50 ring-1 ring-inset ring-gray-200 sm:w-72 sm:shrink-0">
                            <img src={current.url} alt="" className="max-h-full max-w-full object-contain" data-gallery-current={current.path} />
                            {current.main && (
                                <span className="absolute left-2 top-2 rounded-full bg-primary-600 px-2 py-0.5 text-[11px] font-semibold text-white shadow" data-gallery-main-badge>
                                    Main image
                                </span>
                            )}
                        </div>
                        <div className="flex flex-wrap content-start gap-2">
                            {list.map((img, i) => (
                                <button
                                    key={img.path}
                                    type="button"
                                    onClick={() => setIndex(i)}
                                    className={`relative overflow-hidden rounded-lg bg-gray-50 transition ${i === index ? 'ring-2 ring-primary-500' : 'ring-1 ring-gray-200 hover:ring-gray-300'}`}
                                    aria-label={img.main ? 'Show the main image' : `Show image ${i + 1}`}
                                    aria-pressed={i === index}
                                    data-gallery-thumb={i}
                                >
                                    <img src={img.thumb} alt="" className="h-16 w-16 object-cover" loading="lazy" />
                                    {img.main && (
                                        <span className="absolute inset-x-0 bottom-0 bg-primary-600/90 py-0.5 text-center text-[10px] font-semibold text-white">Main</span>
                                    )}
                                </button>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        </Card>
    );
}
