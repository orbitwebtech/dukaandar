import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { useStorePath, useCan } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import Button from '@/Components/Button';
import Badge from '@/Components/Badge';
import Modal from '@/Components/Modal';

// WhatsApp W1: Settings -> WhatsApp. Connects the store's WhatsApp Business app number through Meta Embedded Signup in
// coexistence mode (the number keeps working on the app). The browser only collects the one-time code and the ids Meta
// posts to the page; WhatsappConnectController exchanges the code on the server.

const FB_ORIGIN = /^https:\/\/([a-z0-9-]+\.)*facebook\.com$/;
const FINISH_EVENTS = ['FINISH', 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'];
const PURPOSE_LABELS = { invoice: 'Invoice', review: 'Review request', review_text: 'Review request with suggested review', coupon: 'Coupon' };
const STATUS_COLORS = { APPROVED: 'success', PENDING: 'warning', IN_APPEAL: 'warning', REJECTED: 'danger', FAILED: 'danger', PAUSED: 'danger', DISABLED: 'danger' };

// Meta's JS SDK, loaded once and only when Connect is pressed.
function loadFacebookSdk(meta) {
    if (window.FB) return Promise.resolve(window.FB);
    if (window.__fbSdkPromise) return window.__fbSdkPromise;
    window.__fbSdkPromise = new Promise((resolve, reject) => {
        window.fbAsyncInit = () => {
            window.FB.init({ appId: meta.app_id, autoLogAppEvents: true, xfbml: false, version: meta.graph_version });
            resolve(window.FB);
        };
        const script = document.createElement('script');
        script.src = 'https://connect.facebook.net/en_US/sdk.js';
        script.async = true;
        script.defer = true;
        script.crossOrigin = 'anonymous';
        script.onerror = () => {
            window.__fbSdkPromise = null;
            reject(new Error('Could not load Facebook. Check your internet connection and try again.'));
        };
        document.body.appendChild(script);
    });
    return window.__fbSdkPromise;
}

// The signup's result message: v4 posts waba_id, v5 posts messaging_account_ids; a coexistence finish may not carry the
// number's id (the server then reads it from the account).
function sessionFrom(message) {
    const data = message.data || {};
    const wabaId = data.waba_id || (Array.isArray(data.messaging_account_ids) ? data.messaging_account_ids[0] : null);
    if (!wabaId) return null;
    return {
        waba_id: String(wabaId),
        phone_number_id: data.phone_number_id ? String(data.phone_number_id) : null,
        coexistence: message.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || data.is_on_biz_app === true,
    };
}

export default function WhatsappSettings({ whatsapp }) {
    const url = useStorePath();
    const can = useCan();
    const canUpdate = can('settings.update');
    const { meta, account, templates = [] } = whatsapp;

    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    // The login callback (the code) and the message event (the ids) arrive separately, in either order
    const signup = useRef({ code: null, session: null, sent: false });
    const waitTimer = useRef(null);

    const finish = () => {
        const s = signup.current;
        if (s.sent || !s.code || !s.session) return;
        s.sent = true;
        clearTimeout(waitTimer.current);
        router.post(url('/settings/whatsapp/connect'), { code: s.code, ...s.session }, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    const fail = (message) => {
        signup.current.sent = true;
        clearTimeout(waitTimer.current);
        setBusy(false);
        setError(message);
    };

    useEffect(() => {
        const onMessage = (event) => {
            if (!FB_ORIGIN.test(event.origin)) return;
            let message;
            try {
                message = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
            } catch {
                return; // another Facebook message, not the signup's
            }
            if (message?.type !== 'WA_EMBEDDED_SIGNUP' || signup.current.sent) return;
            if (FINISH_EVENTS.includes(message.event)) {
                const session = sessionFrom(message);
                if (!session) return fail('Meta did not say which WhatsApp account was connected. Please try again.');
                signup.current.session = session;
                finish();
            } else if (message.event === 'CANCEL') {
                fail('Setup was closed before it finished. Nothing was saved.');
            } else if (message.event === 'ERROR') {
                fail(message.data?.error_message || 'Meta reported an error during setup. Please try again.');
            }
        };
        window.addEventListener('message', onMessage);
        return () => {
            window.removeEventListener('message', onMessage);
            clearTimeout(waitTimer.current);
        };
    }, []);

    async function connect() {
        setError(null);
        setBusy(true);
        signup.current = { code: null, session: null, sent: false };

        let FB;
        try {
            FB = await loadFacebookSdk(meta);
        } catch (e) {
            return fail(e.message);
        }

        FB.login((response) => {
            const code = response?.authResponse?.code;
            if (!code) return fail('Setup was closed before it finished. Nothing was saved.');
            signup.current.code = code;
            finish();
            // the ids normally arrive first or within a moment
            if (!signup.current.sent) {
                waitTimer.current = setTimeout(() => fail('Meta did not finish the setup. Please try again.'), 8000);
            }
        }, {
            config_id: meta.config_id,
            response_type: 'code',
            override_default_response_type: true,
            extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3' },
        });
    }

    const post = (path) => {
        setBusy(true);
        router.post(url(path), {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    // asked in the app's own confirmation box (the theme's Modal), not the browser's confirm()
    const [confirmDisconnect, setConfirmDisconnect] = useState(false);
    const disconnect = () => {
        setBusy(true);
        router.delete(url('/settings/whatsapp'), {
            preserveScroll: true,
            onFinish: () => { setBusy(false); setConfirmDisconnect(false); },
        });
    };

    if (!account) {
        return (
            <Card>
                <CardHeader title="WhatsApp" subtitle="Send invoices, review requests and coupons from your own WhatsApp Business number" />
                <div className="max-w-2xl space-y-4">
                    <p className="text-sm text-gray-600">
                        Connect the number you use on the WhatsApp Business app. You keep using the app on your phone as usual:
                        messages sent from this website appear in your chats there too.
                    </p>
                    <ul className="space-y-1 text-sm text-gray-600 list-disc pl-5">
                        <li>The number must be on the <span className="font-medium">WhatsApp Business app</span> (version 2.24.17 or newer), not personal WhatsApp.</li>
                        <li>Keep your phone nearby: Meta asks you to scan a QR code in the app.</li>
                        <li>Meta charges your business for each message sent from this website (WhatsApp pricing).</li>
                    </ul>
                    {error && <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
                    {canUpdate ? (
                        <Button type="button" variant="success" onClick={connect} loading={busy}>
                            {busy ? 'Waiting for Meta…' : 'Connect WhatsApp Business app'}
                        </Button>
                    ) : (
                        <p className="text-sm text-gray-500">Ask the store owner or a manager to connect WhatsApp.</p>
                    )}
                </div>
            </Card>
        );
    }

    const connected = account.status === 'connected';

    return (
        <div className="space-y-6">
            <Card>
                <CardHeader
                    title="WhatsApp"
                    subtitle="Messages are sent from this number"
                    action={canUpdate && (
                        <Button type="button" variant="outline" size="sm" onClick={() => setConfirmDisconnect(true)} disabled={busy}>Disconnect</Button>
                    )}
                />
                <div className="flex flex-wrap items-center gap-3">
                    <span className="text-base font-semibold text-gray-900">{account.display_phone_number || 'WhatsApp number'}</span>
                    <Badge color={connected ? 'success' : 'warning'}>{connected ? 'Connected' : 'Setup not finished'}</Badge>
                    {account.is_coexistence && <Badge color="blue">Also on the WhatsApp Business app</Badge>}
                </div>
                {account.verified_name && <p className="mt-1 text-sm text-gray-500">Customers see it as {account.verified_name}</p>}
                {connected && account.connected_at && (
                    <p className="mt-1 text-xs text-gray-400">Connected on {new Date(account.connected_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })}</p>
                )}
                {!connected && (
                    <div className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4">
                        <p className="text-sm text-amber-900">{account.last_error || 'The connection is saved but setup has not finished.'}</p>
                        {canUpdate && (
                            <Button type="button" size="sm" className="mt-3" onClick={() => post('/settings/whatsapp/retry')} loading={busy}>
                                Retry setup
                            </Button>
                        )}
                    </div>
                )}
            </Card>

            {connected && (
                <Card>
                    <CardHeader
                        title="Message templates"
                        subtitle="WhatsApp only delivers messages a business starts with a template Meta has approved. Approval usually takes minutes, sometimes up to a day."
                        action={canUpdate && (
                            <Button type="button" variant="outline" size="sm" onClick={() => post('/settings/whatsapp/templates/sync')} disabled={busy}>Refresh</Button>
                        )}
                    />
                    {templates.length === 0 ? (
                        <p className="text-sm text-gray-500">No templates yet. Press Refresh to send them to Meta.</p>
                    ) : (
                        <ul className="divide-y divide-gray-100">
                            {templates.map((t) => (
                                <li key={t.purpose} className="flex flex-wrap items-start justify-between gap-2 py-3">
                                    <div>
                                        <p className="text-sm font-medium text-gray-900">{PURPOSE_LABELS[t.purpose] || t.purpose}</p>
                                        <p className="text-xs text-gray-400">{t.name}{t.category ? ` · ${t.category.toLowerCase()}` : ''}</p>
                                        {t.rejected_reason && <p className="mt-1 text-xs text-red-600">{t.rejected_reason}</p>}
                                    </div>
                                    <Badge color={STATUS_COLORS[t.status] || 'gray'}>{t.status === 'FAILED' ? 'NOT SENT' : t.status}</Badge>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            )}

            {connected && <AutoSendCard auto={whatsapp.auto || {}} templates={templates} canUpdate={canUpdate} />}

            <Modal show={confirmDisconnect} onClose={() => !busy && setConfirmDisconnect(false)} title="Disconnect WhatsApp?" maxWidth="md">
                <div className="space-y-4 pt-1">
                    <p className="text-sm text-gray-600">
                        Your number keeps working on the WhatsApp Business app, but this website will stop sending messages from it.
                        Automatic sending is turned off. You can connect again at any time.
                    </p>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" onClick={() => setConfirmDisconnect(false)} disabled={busy}>Cancel</Button>
                        <Button type="button" variant="danger" onClick={disconnect} loading={busy}>
                            {busy ? 'Disconnecting…' : 'Disconnect'}
                        </Button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}

// W5: the automatic messages, turned on by a new connection (user decision 2026-12-15). Saved the moment a switch is flipped.
// The review request is never automatic: it is sent by hand from the order page.
const AUTO_SWITCHES = [
    { purpose: 'invoice', label: 'Send the invoice automatically', help: 'When an order is created as Confirmed or Delivered, its invoice PDF is sent to the customer.' },
    { purpose: 'coupon', label: 'Send coupons automatically', help: 'When a coupon is issued to a customer (by hand or automatically after a purchase), it is sent to them.' },
];

function AutoSendCard({ auto, templates, canUpdate }) {
    const url = useStorePath();
    const [saving, setSaving] = useState(false);
    const status = Object.fromEntries(templates.map((t) => [t.purpose, t.status]));

    const toggle = (purpose) => {
        const next = { invoice: !!auto.invoice, coupon: !!auto.coupon, [purpose]: !auto[purpose] };
        router.post(url('/settings/whatsapp/auto-send'), next, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <Card>
            <CardHeader
                title="Automatic sending"
                subtitle="Messages sent by themselves from this number. Both are turned on when you connect WhatsApp; you can turn either off, and you can always send by hand from the order and customer pages."
            />
            <ul className="divide-y divide-gray-100">
                {AUTO_SWITCHES.map(({ purpose, label, help }) => {
                    const on = !!auto[purpose];
                    return (
                        <li key={purpose} className="flex items-start gap-3 py-3">
                            <button
                                type="button"
                                role="switch"
                                aria-checked={on}
                                aria-label={label}
                                onClick={() => toggle(purpose)}
                                disabled={!canUpdate || saving}
                                className={`relative mt-0.5 inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 ${
                                    on ? 'bg-primary-500' : 'bg-gray-200'
                                }`}
                            >
                                <span className={`pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ${on ? 'translate-x-5' : 'translate-x-0'}`} />
                            </button>
                            <div>
                                <p className="text-sm font-medium text-gray-900">{label}</p>
                                <p className="text-xs text-gray-500">{help}</p>
                                {on && status[purpose] !== 'APPROVED' && (
                                    <p className="mt-1 text-xs text-amber-700">Nothing is sent until Meta approves this message template.</p>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ul>
            <p className="border-t border-gray-100 pt-3 text-xs text-gray-500">
                Review requests are sent by hand from the order page: open a Delivered order and press "Send review request on WhatsApp".
            </p>
        </Card>
    );
}
