@extends('legal.layout')

@section('title', 'Terms of Service')

@section('content')
    <section>
        <p>
            These terms apply to everyone who uses Dukaandar, the shop management system operated by
            {{ config('legal.business_name') ?: '(not set)' }} ("we", "us"). By creating an account or using Dukaandar,
            you agree to them on behalf of yourself and the business you use it for.
        </p>
    </section>

    <section>
        <h2>1. The service</h2>
        <p>
            Dukaandar lets a shop manage its products, stock, purchases, customers, orders, invoices, coupons, offers and
            reports, and, if the shop connects its WhatsApp Business number, send invoices, Google review requests and
            coupons to its customers on WhatsApp. We may improve or change features over time.
        </p>
    </section>

    <section>
        <h2>2. Accounts</h2>
        <ul>
            <li>Give correct details when you sign up, and keep your password secret.</li>
            <li>The shop owner is responsible for the team members they add and the permissions they give them.</li>
            <li>You are responsible for what is done through your account.</li>
        </ul>
    </section>

    <section>
        <h2>3. Your data and your customers' data</h2>
        <ul>
            <li>The records you enter remain yours. You allow us to store and process them only to provide Dukaandar to you, as described in our <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.</li>
            <li>You may enter your customers' details only if you are allowed to, and you are responsible for using them lawfully.</li>
        </ul>
    </section>

    <section>
        <h2>4. WhatsApp messaging</h2>
        <ul>
            <li>WhatsApp messaging is provided by Meta through the WhatsApp Business Platform. By connecting a number you also accept Meta's terms, including the <a href="https://www.whatsapp.com/legal/business-terms" target="_blank" rel="noopener noreferrer">WhatsApp Business Terms</a>, the <a href="https://business.whatsapp.com/policy" target="_blank" rel="noopener noreferrer">WhatsApp Business Messaging Policy</a> and the <a href="https://www.whatsapp.com/legal/commerce-policy" target="_blank" rel="noopener noreferrer">WhatsApp Commerce Policy</a>.</li>
            <li>Send messages only to customers who gave you their WhatsApp number and agreed to hear from you, and stop messaging anyone who asks you to.</li>
            <li>Messages go out only with message templates Meta has approved. Meta decides on approval, delivery and your number's messaging limits; we cannot guarantee that a message is delivered.</li>
            <li>Meta charges for WhatsApp messages. These charges, and any fees for using Dukaandar, are as agreed separately between you and us.</li>
            <li>You can disconnect WhatsApp at any time in Dukaandar (Settings → WhatsApp); see our <a href="{{ route('legal.data-deletion') }}">Data Deletion</a> page for the full steps.</li>
        </ul>
    </section>

    <section>
        <h2>5. Acceptable use</h2>
        <p>Do not use Dukaandar to break the law, to send spam or misleading messages, to harm others, or to try to get into data or parts of the system you are not allowed to use.</p>
    </section>

    <section>
        <h2>6. Availability</h2>
        <p>We work to keep Dukaandar running and your data safe, but the service is provided "as is", and it may sometimes be unavailable, for example during maintenance. Keep your own copies of records you cannot afford to lose.</p>
    </section>

    <section>
        <h2>7. Liability</h2>
        <p>To the extent the law allows, we are not liable for indirect losses, such as lost profits or lost business, or for problems caused by services we do not control, including WhatsApp and Meta.</p>
    </section>

    <section>
        <h2>8. Ending use</h2>
        <p>You can stop using Dukaandar at any time and ask us to delete your data (see <a href="{{ route('legal.data-deletion') }}">Data Deletion</a>). We may suspend an account that breaks these terms.</p>
    </section>

    <section>
        <h2>9. Changes</h2>
        <p>If we change these terms, we will update the date at the top of this page. Continuing to use Dukaandar after a change means you accept the new terms.</p>
    </section>

    <section>
        <h2>10. Law and contact</h2>
        <p>
            These terms are governed by the laws that apply in {{ config('legal.jurisdiction') ?: '(not set)' }}, and its courts
            handle any dispute. Questions:
            <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a>,
            {{ config('legal.business_name') ?: '(not set)' }}, {{ config('legal.address') ?: '(not set)' }}.
        </p>
    </section>
@endsection
