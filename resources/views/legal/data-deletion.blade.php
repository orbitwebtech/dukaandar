@extends('legal.layout')

@section('title', 'Data Deletion')

@section('content')
    <section>
        <p>
            This page explains how to have your data deleted from Dukaandar, and how to remove Dukaandar's access to a
            WhatsApp Business number.
        </p>
    </section>

    <section>
        <h2>1. Delete a shop account and its data</h2>
        <ol>
            <li>Send an email to <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a> from the email address of the account's owner, with the subject "Delete my Dukaandar data" and the name of your organization or store.</li>
            <li>We may reply to confirm the request comes from the owner.</li>
            <li>We delete the account and the shop's data within 30 days of confirming the request, and email you when it is done.</li>
        </ol>
        <p>
            This deletes the users, stores, products, stock history, purchases, expenses, customers, orders, invoices,
            coupons, offers, WhatsApp connection and message log of that organization. We may keep a record only where
            the law requires it. Copies in our backups are removed as those backups are replaced.
        </p>
    </section>

    <section>
        <h2>2. Delete a single customer's data</h2>
        <ul>
            <li><strong>If you are a shop's customer:</strong> ask the shop to delete your details. You can also write to <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a> with the shop's name and your WhatsApp number; we will pass your request to the shop and help it delete your data.</li>
            <li><strong>If you are a shop:</strong> deleting a customer in Dukaandar hides them but keeps them in your records, so your reports and stock history stay correct. To erase a customer completely, email us with the customer's name and number.</li>
        </ul>
    </section>

    <section>
        <h2>3. Remove Dukaandar's access to your WhatsApp number</h2>
        <ol>
            <li><strong>In Dukaandar:</strong> open Settings → WhatsApp and press <strong>Disconnect</strong>. Dukaandar deletes its access token and its copy of your message templates straight away and turns automatic sending off; nothing more is sent from Dukaandar.</li>
            <li><strong>At Meta:</strong> open Meta Business Settings → Integrations → Connected apps, select Dukaandar and remove it.</li>
            <li><strong>On your phone</strong> (if the number is on the WhatsApp Business app): open the app → Settings → Account → Business Platform → Disconnect.</li>
        </ol>
        <p>Your WhatsApp Business app keeps working on your phone, with your chats, after you disconnect. Dukaandar never stores those chats.</p>
    </section>

    <section>
        <h2>4. Questions</h2>
        <p>
            Write to <a href="mailto:{{ config('legal.email') }}">{{ config('legal.email') ?: '(not set)' }}</a>.
            Read more in our <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.
        </p>
    </section>
@endsection
