<?php

namespace Tests\Feature;

use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * The public legal pages Meta's App Review needs (Privacy Policy, Terms of Service, Data deletion instructions): plain
 * HTML (the text is in the page without JavaScript), open to guests and logged-in users alike, with the business
 * details from config/legal.php - and a visible "(not set)" while a detail is missing.
 */
class LegalPagesTest extends TestCase
{
    use StockLedgerFixtures;

    private const PAGES = [
        '/privacy-policy' => 'Privacy Policy',
        '/terms' => 'Terms of Service',
        '/data-deletion' => 'Data Deletion',
    ];

    private function business(): void
    {
        config(['legal.business_name' => 'Example Traders', 'legal.address' => '12 Market Road, Surat',
            'legal.email' => 'privacy@example.test', 'legal.jurisdiction' => 'Surat, Gujarat, India']);
    }

    public function test_each_page_opens_for_a_guest_with_its_text_in_the_html_and_the_business_details(): void
    {
        $this->business();

        foreach (self::PAGES as $path => $title) {
            $this->assertGuest();
            $this->get($path)->assertOk()
                ->assertSee("<h1 class=\"text-2xl font-bold text-gray-900\">{$title}</h1>", false)
                ->assertSee('Example Traders')
                ->assertSee('12 Market Road, Surat')
                ->assertSee('mailto:privacy@example.test', false)
                ->assertDontSee('(not set)')
                ->assertDontSee('data-page=', false); // a Blade page, not an Inertia page rendered by JavaScript
        }

        $this->get('/terms')->assertSee('Surat, Gujarat, India');
        $this->get('/privacy-policy')->assertSee('does <strong>not</strong> store the conversations', false);
        $this->get('/data-deletion')->assertSee('Business Platform → Disconnect')->assertSee('Integrations → Connected apps');
    }

    public function test_each_page_also_opens_for_a_logged_in_user(): void
    {
        $this->setUpLedgerFixtures(); // logs the store owner in
        $this->business();

        foreach (array_keys(self::PAGES) as $path) {
            $this->assertAuthenticated();
            $this->get($path)->assertOk()->assertSee('Example Traders');
        }
    }

    public function test_a_missing_business_detail_shows_as_not_set(): void
    {
        config(['legal.business_name' => null, 'legal.address' => null, 'legal.email' => null, 'legal.jurisdiction' => null]);

        foreach (array_keys(self::PAGES) as $path) {
            $this->get($path)->assertOk()->assertSee('(not set)');
        }
    }

    public function test_the_pages_link_to_each_other_and_the_login_page_links_to_them(): void
    {
        $page = $this->get('/privacy-policy')->assertOk();
        foreach (array_keys(self::PAGES) as $path) {
            $page->assertSee('href="' . url($path) . '"', false);
        }

        $this->assertStringContainsString('href="/privacy-policy"', file_get_contents(resource_path('js/Layouts/GuestLayout.jsx')));
    }
}
