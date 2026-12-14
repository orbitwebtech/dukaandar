import { useEffect } from 'react';
import { router } from '@inertiajs/react';

// WhatsApp W2-W4: a message sent from the store's connected number (Cloud API), as the order and customer pages show it
const WA_STATUS = {
    queued: { label: 'Waiting to send', color: 'text-gray-500' },
    sending: { label: 'Sending…', color: 'text-gray-500' },
    sent: { label: 'Sent', color: 'text-emerald-700' },
    delivered: { label: 'Delivered', color: 'text-emerald-700' },
    read: { label: 'Read', color: 'text-emerald-700' },
    failed: { label: 'Not delivered', color: 'text-red-600' },
};
const WA_WAITING = ['queued', 'sending', 'sent'];
const waTime = (iso) => iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : '';

// The latest message of one kind (invoice / review / a coupon): status, time, and why it failed
export default function WhatsappStatusLine({ message, className = '' }) {
    if (!message) return null;
    const status = WA_STATUS[message.status];
    return (
        <p className={`text-sm ${status?.color || 'text-gray-500'} ${className}`}>
            WhatsApp: <span className="font-medium">{status?.label || message.status}</span>
            {' · '}{waTime(message.read_at || message.delivered_at || message.sent_at || message.failed_at || message.created_at)}
            {message.status === 'failed' && message.error && <span className="block text-xs mt-0.5">{message.error}</span>}
        </p>
    );
}

// Delivery status arrives from Meta's webhook: while any of the messages is on its way, the page's `whatsapp` prop is
// reloaded every 5 seconds for a minute
export function useWhatsappStatusRefresh(messages) {
    const waiting = messages.filter((m) => m && WA_WAITING.includes(m.status));
    const key = waiting.map((m) => `${m.id}:${m.status}`).join(',');
    useEffect(() => {
        if (!key) return undefined;
        let tries = 0;
        const timer = setInterval(() => {
            tries += 1;
            if (tries > 12) return clearInterval(timer);
            router.reload({ only: ['whatsapp'], preserveScroll: true });
        }, 5000);
        return () => clearInterval(timer);
    }, [key]);
}
