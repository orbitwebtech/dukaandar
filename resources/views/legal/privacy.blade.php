@extends('legal.layout')

@section('title', 'Privacy Policy')

@section('content')
    <section>
        <p>
            Dukaandar is an online system that clothing and garment shops use to manage their products, stock, purchases,
            customers, orders, invoices, coupons and offers, and to send messages to their customers on WhatsApp. It is
            operated by {{ config('legal.business_name') ?: '(not set)' }} ("we", "us"). This policy explains what
            information Dukaandar stores, why, who it is shared with, and how it can be deleted.
        </p>
    </section>

    <section>
        <h2>1. Who is responsible for which data</h2>
        <ul>
            <li><strong>Shop accounts.</strong> For the people who sign up and use Dukaandar (shop owners and their team members), we decide how their account data is used.</li>
            <li><strong>A shop's customers.</strong> The information a shop enters about its own customers belongs to that shop. The shop decides how it is used; we store and process it only to provide Dukaandar to the shop. A shop's customer who has a question about their data should first contact the shop.</li>
        </ul>
    </section>

    <section>
        <h2>2. What we store</h2>
        <ul>
            <li><strong>Account details:</strong> name, email address, phone number and password. Passwords are stored only as a secure hash, never as readable text.</li>
            <li><strong>Shop details:</strong> organization and store names, phone number, address, logo, and the shop's settings (for example invoice text and its Google review link).</li>
            <li><strong>A shop's customers:</strong> name and WhatsApp number, and, if the shop adds them, city, address, birthday, anniversary, size preference and notes, together with their order history and totals.</li>
            <li><strong>Business records:</strong> products and their images, stock and stock history, purchases, expenses, orders, invoices, coupons and offers.</li>
            <li><strong>WhatsApp, when a shop connects its WhatsApp Business number:</strong> the number and its WhatsApp account identifiers, the access token Meta issues for it (stored encrypted), the status of the shop's message templates, and a log of each message Dukaandar sends: the recipient's number, the template used, the values filled into it (such as the customer's name, order number, coupon code or review link) and its delivery status (sent, delivered, read or failed).</li>
            <li><strong>Technical data:</strong> a session cookie that keeps you logged in and a security cookie that protects forms (see section 6), and the server logs a website normally keeps.</li>
        </ul>
        <p>
            Dukaandar does <strong>not</strong> store the conversations on a shop's WhatsApp number. Messages customers
            send to the shop, messages the shop types on its phone, and the chat history and contacts that WhatsApp can
            share when a number is connected are not saved by Dukaandar; those conversations stay in the WhatsApp
            Business app on the shop's phone.
        </p>
    </section>

    <section>
        <h2>3. How we use it</h2>
        <ul>
            <li>To provide Dukaandar: to log you in, show your shop's records, create invoices and reports, and keep stock correct.</li>
            <li>To send WhatsApp messages <strong>on the shop's instruction</strong>: an invoice, a Google review request or a coupon, either when the shop presses a send button or automatically when the shop has turned that option on. Messages are sent from the shop's own WhatsApp Business number.</li>
            <li>To send account emails, such as the link that verifies your email address.</li>
            <li>To keep the service secure and working, and to fix problems.</li>
        </ul>
        <p>We do not sell personal data, we do not use it for advertising, and we do not use analytics or advertising trackers.</p>
    </section>

    <section>
        <h2>4. Who we share it with</h2>
        <ul>
            <li><strong>Meta Platforms (WhatsApp Business Platform).</strong> When a shop connects WhatsApp, the connection is made through Meta's own sign-up window, and every message Dukaandar sends goes through Meta's WhatsApp Cloud API, together with the recipient's number and the message content. Meta handles this data under its own terms and policies, including the <a href="https://www.whatsapp.com/legal/business-terms" target="_blank" rel="noopener noreferrer">WhatsApp Business Terms</a> and <a href="https://www.whatsapp.com/legal/privacy-policy" target="_blank" rel="noopener noreferrer">WhatsApp Privacy Policy</a>.</li>
            <li><strong>Google (Gemini API).</strong> When a shop presses "Suggest a review" on an order, the shop's name and the names of up to two products in that order are sent to Google's Gemini API, which writes the suggested review. No customer details, phone numbers, order numbers or prices are sent. Google may use this content to improve its products, under the <a href="https://ai.google.dev/gemini-api/terms" target="_blank" rel="noopener noreferrer">Gemini API Additional Terms</a> and the <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Google Privacy Policy</a>.</li>
            <li><strong>Our hosting provider,</strong> which runs the servers and database Dukaandar is stored on.</li>
            <li><strong>Our email provider,</strong> which delivers account emails.</li>
            <li><strong>fonts.bunny.net,</strong> which serves the website's font; your browser contacts it when a page loads.</li>
            <li><strong>Authorities,</strong> only when the law requires us to.</li>
        </ul>
        <p>A shop's data is visible only to that shop's own owner and team members, according to the permissions the owner gives them.</p>
    </section>

    <section>
        <h2>5. How long we keep it, and deletion</h2>
        <p>
            We keep a shop's data while its account is in use. When a shop deletes a customer or an order inside
            Dukaandar, the record is hidden but kept in the shop's records, so that its reports and stock history stay
            correct. To have data erased permanently, see our <a href="{{ route('legal.data-deletion') }}">Data Deletion</a> page.
            Disconnecting WhatsApp in Dukaandar deletes the access token straight away.
        </p>
    </section>

    <section>
        <h2>6. Cookies</h2>
        <p>
            Dukaandar uses only the cookies it needs to work: a session cookie that keeps you logged in, and a security
            (CSRF) cookie that protects forms. The Settings page that connects WhatsApp loads Meta's sign-up script,
            which may set Meta's own cookies when you use it.
        </p>
    </section>

    <section>
        <h2>7. Security</h2>
        <p>
            We use HTTPS, store passwords as secure hashes and WhatsApp access tokens encrypted, and limit each team
            member to the parts of a shop the owner allows. No system is completely secure, but we work to protect the
            data we hold.
        </p>
    </section>

    <section>
        <h2>8. Your choices and rights</h2>
        <p>
            You can see and correct your account and shop details in Dukaandar at any time. You can ask us for a copy of
            your data, for a correction, or for deletion by writing to
            <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a>. A shop's
            customer can ask the shop, or write to us and we will pass the request to the shop.
        </p>
    </section>

    <section>
        <h2>9. Children</h2>
        <p>Dukaandar is a business tool and is not meant for children.</p>
    </section>

    <section>
        <h2>10. Changes to this policy</h2>
        <p>If we change this policy, we will update the date at the top of this page.</p>
    </section>

    <section>
        <h2>11. Contact</h2>
        <p>
            {{ config('legal.business_name') ?: '(not set)' }}, {{ config('legal.address') ?: '(not set)' }}<br>
            Email: <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a>
        </p>
    </section>
@endsection
