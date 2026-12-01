/**
 * "(SKU: XXXXX)" next to a product / variant name. Product names may repeat within a store,
 * so wherever a name could be ambiguous the SKU identifies the product. Renders nothing without a SKU.
 */
export default function SkuTag({ sku, className = '' }) {
    if (!sku) return null;
    return <span className={`ml-1 whitespace-nowrap font-mono text-[11px] font-normal text-gray-400 ${className}`}>(SKU: {sku})</span>;
}
