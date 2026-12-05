<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PromoCardsManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_panel_exposes_page_management_after_settings_and_default_cards(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $html = $this->actingAs($admin)->get('/?tab=admin')->assertOk()->getContent();

        $systemPos = strpos($html, 'data-nav-group="system"');
        $pageMgmtPos = strpos($html, 'data-nav-group="page-management"');
        $this->assertNotFalse($systemPos);
        $this->assertNotFalse($pageMgmtPos);
        $this->assertGreaterThan($systemPos, $pageMgmtPos, 'Page Management must appear after System Settings in the sidebar');

        $this->assertStringContainsString('id="admin-sec-page-management"', $html);
        $this->assertStringContainsString('id="setting-promo-cards-enabled"', $html);
        $this->assertStringContainsString('id="admin-promo-cards-list"', $html);
        $this->assertStringContainsString('PROMO ASSURED', $html);
        $this->assertStringContainsString('EXCLUSIVE OUTSTATION OFFERS', $html);
        $this->assertStringContainsString('Free Cancellations', $html);

        $js = file_get_contents(public_path('js/app.js')) ?: '';
        $this->assertStringContainsString('window.saveAdminPromoCards', $js);
        $this->assertStringContainsString('window.addAdminPromoCard', $js);
        $this->assertStringContainsString('window.renderAdminPromoCardsEditor', $js);
    }

    public function test_admin_can_customize_hide_add_and_persist_promo_cards_on_homepage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);

        // Non-admin cannot modify promo cards
        $this->actingAs($customer)
            ->postJson('/api/admin/settings/promo-cards', [
                'promo_cards_enabled' => true,
                'cards' => [
                    ['badge' => 'HACK', 'title' => 'Nope'],
                ],
            ])
            ->assertForbidden();

        // Admin saves customized card set (1 visible, 1 hidden, 1 with unsafe URL sanitized)
        $res = $this->actingAs($admin)
            ->postJson('/api/admin/settings/promo-cards', [
                'promo_cards_enabled' => true,
                'cards' => [
                    [
                        'id' => 'promo_1',
                        'badge' => 'MURSHIDABAD SPECIAL',
                        'title' => 'Save 15% on Weekend Rides',
                        'subtitle' => 'Flat savings on Murshidabad to Kolkata cabs.',
                        'theme' => 'violet',
                        'image_url' => '',
                        'action_type' => 'tab_roundtrip',
                        'action_value' => '',
                        'is_active' => true,
                    ],
                    [
                        'id' => 'promo_2',
                        'badge' => 'HIDDEN CARD',
                        'title' => 'Should Not Render Publicly',
                        'subtitle' => 'Hidden description',
                        'theme' => 'emerald',
                        'action_type' => 'explore',
                        'is_active' => false,
                    ],
                    [
                        'id' => 'promo_3',
                        'badge' => 'SAFE LINK CHECK',
                        'title' => 'Local Hourly Package',
                        'subtitle' => 'Fixed 8h/80km packages',
                        'theme' => 'crimson',
                        'action_type' => 'url',
                        'action_value' => 'javascript:alert(1)',
                        'is_active' => true,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('promo_cards_settings.promo_cards.0.badge', 'MURSHIDABAD SPECIAL')
            ->assertJsonPath('promo_cards_settings.promo_cards.2.action_value', '');

        $homeHtml = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $promoStart = strpos($homeHtml, 'id="rental-promo-section"');
        $promoEnd = strpos($homeHtml, 'id="pill-step-1"');
        $this->assertNotFalse($promoStart);
        $this->assertNotFalse($promoEnd);
        $promoSectionHtml = substr($homeHtml, $promoStart, $promoEnd - $promoStart);

        $this->assertStringContainsString('MURSHIDABAD SPECIAL', $promoSectionHtml);
        $this->assertStringContainsString('Save 15% on Weekend Rides', $promoSectionHtml);
        $this->assertStringContainsString('promo-theme-violet', $promoSectionHtml);
        $this->assertStringContainsString('Local Hourly Package', $promoSectionHtml);
        $this->assertStringContainsString('promo-theme-crimson', $promoSectionHtml);
        $this->assertStringNotContainsString('Should Not Render Publicly', $promoSectionHtml);
        $this->assertStringNotContainsString('javascript:alert(1)', $promoSectionHtml);

        // Master toggle hides the entire promo section cleanly
        $this->actingAs($admin)
            ->postJson('/api/admin/settings/promo-cards', [
                'promo_cards_enabled' => false,
                'cards' => $res->json('promo_cards_settings.promo_cards'),
            ])
            ->assertOk()
            ->assertJsonPath('promo_cards_settings.promo_cards_enabled', '0');

        $hiddenHtml = $this->actingAs($customer)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('id="rental-promo-section" style="display:none;"', $hiddenHtml);
    }

    public function test_admin_can_upload_promo_card_image(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);

        $file = UploadedFile::fake()->image('promo-banner.jpg', 600, 300);

        $this->actingAs($customer)
            ->post('/api/admin/settings/promo-cards/upload-image', ['image' => $file], ['Accept' => 'application/json'])
            ->assertForbidden();

        $res = $this->actingAs($admin)
            ->post('/api/admin/settings/promo-cards/upload-image', ['image' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $imageUrl = (string) $res->json('image_url');
        $this->assertStringStartsWith('/uploads/promo-cards/', $imageUrl);
        $fullPath = public_path(ltrim($imageUrl, '/'));
        $this->assertFileExists($fullPath);
        @unlink($fullPath);
    }
}
