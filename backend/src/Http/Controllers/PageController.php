<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\RawResponse;
use App\Core\Settings;
use App\Domain\Ads\NetworkService;
use App\Domain\Business\BusinessService;

/**
 * The public pages.
 *
 * The page of a business is rendered on the server and not by the single
 * page application, for two reasons. A search engine must be able to read
 * it, and a link preview service (the one WhatsApp, Facebook and X use to
 * show a card under a shared link) does not run JavaScript at all.
 *
 * It is also the only place where an external publisher tag may live.
 * Google's publisher policy does not allow advertising to be integrated into
 * a software application, so the tag belongs to the public pages and never
 * to the app.
 */
final class PageController extends Controller
{
    /**
     * The page of a business: /b/{slug}
     */
    public function business(Request $request, array $params): RawResponse
    {
        $slug = (string) ($params['slug'] ?? '');
        if ($slug === '') {
            throw \App\Core\HttpException::notFound('There is no business at this address.');
        }

        $profile = BusinessService::publicProfile($slug);
        $profileId = (int) ($profile['id'] ?? 0);

        // The visit is counted without a signed-in account.
        try {
            BusinessService::recordView($profileId, null, 'page');
        } catch (\Throwable $e) {
            // A view that cannot be counted must not break the page.
        }

        $appUrl = rtrim((string) Config::str('APP_URL', 'http://localhost'), '/');
        $pageUrl = $appUrl . '/b/' . rawurlencode($slug);

        $products = is_array($profile['products'] ?? null) ? $profile['products'] : [];
        $portfolio = is_array($profile['portfolio'] ?? null) ? $profile['portfolio'] : [];

        $subunits = max(1, Settings::settingInt('business.currency_subunits', null, 100));
        $currency = (string) ($profile['currency'] ?? Settings::settingString('business.currency', null, 'NGN'));

        $description = trim((string) ($profile['tagline'] ?? ''));
        if ($description === '') {
            $description = trim((string) ($profile['description'] ?? ''));
        }
        if ($description === '') {
            $description = $profile['name'] . ' on JiSo.';
        }

        $whatsapp = trim((string) ($profile['whatsapp'] ?? ''));
        $phone = trim((string) ($profile['phone'] ?? ''));
        $waNumber = preg_replace('/\D+/', '', $whatsapp !== '' ? $whatsapp : $phone);
        $waLink = $waNumber !== '' ? 'https://wa.me/' . $waNumber : '';

        $html = $this->renderBusinessPage([
            'profile' => $profile,
            'products' => $products,
            'portfolio' => $portfolio,
            'subunits' => $subunits,
            'currency' => $currency,
            'description' => $description,
            'page_url' => $pageUrl,
            'app_url' => $appUrl,
            'wa_link' => $waLink,
            'snippet' => $this->pageSnippet(),
        ]);

        return RawResponse::html($html);
    }

    /**
     * The publisher tag of the public pages, if an administrator set one.
     */
    private function pageSnippet(): string
    {
        try {
            if (!Settings::enabled('ads.external_networks', null)) {
                return '';
            }
            $network = NetworkService::networkForPage('business');
            if ($network === null) {
                return '';
            }
            return (string) ($network['snippet'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The HTML of the page.
     *
     * @param array<string,mixed> $view
     */
    private function renderBusinessPage(array $view): string
    {
        $profile = $view['profile'];
        $e = static fn (mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');

        $name = (string) ($profile['name'] ?? '');
        $tagline = (string) ($profile['tagline'] ?? '');
        $description = (string) $view['description'];
        $pageUrl = (string) $view['page_url'];
        $appUrl = (string) $view['app_url'];
        $subunits = (int) $view['subunits'];
        $currency = (string) $view['currency'];

        $money = static function (int $units) use ($subunits, $currency): string {
            $major = intdiv($units, $subunits);
            $minor = $units % $subunits;
            $sign = $minor > 0 ? '.' . str_pad((string) $minor, strlen((string) $subunits) - 1, '0', STR_PAD_LEFT) : '';
            return $currency . ' ' . number_format($major) . $sign;
        };

        $rows = '';
        foreach ($view['products'] as $product) {
            $rows .= '<li class="product"><div class="product__name">'
                . $e($product['name'] ?? '')
                . '</div><div class="product__price">' . $e($money((int) ($product['price_units'] ?? 0)))
                . '</div>';
            $note = trim((string) ($product['description'] ?? ''));
            if ($note !== '') {
                $rows .= '<div class="product__note">' . $e($note) . '</div>';
            }
            $rows .= '</li>';
        }
        if ($rows === '') {
            $rows = '<li class="product product--empty">This business has not published a catalogue yet.</li>';
        }

        $work = '';
        foreach ($view['portfolio'] as $item) {
            $work .= '<li class="work"><div class="work__title">' . $e($item['title'] ?? '')
                . '</div><div class="work__note">' . $e($item['description'] ?? '') . '</div></li>';
        }
        if ($work === '') {
            $work = '<li class="work work--empty">No project has been published yet.</li>';
        }

        $contact = '';
        $address = trim((string) ($profile['address'] ?? ''));
        $city = trim((string) ($profile['city'] ?? ''));
        if ($address !== '' || $city !== '') {
            $contact .= '<div class="contact"><span class="contact__label">Where</span><span>' . $e(trim($address . ($address !== '' && $city !== '' ? ', ' : '') . $city)) . '</span></div>';
        }
        if ((string) ($profile['phone'] ?? '') !== '') {
            $contact .= '<div class="contact"><span class="contact__label">Phone</span><span>' . $e($profile['phone']) . '</span></div>';
        }
        if ((string) ($profile['email'] ?? '') !== '') {
            $contact .= '<div class="contact"><span class="contact__label">Email</span><span>' . $e($profile['email']) . '</span></div>';
        }
        if ((string) ($profile['website'] ?? '') !== '') {
            $site = (string) $profile['website'];
            if (!preg_match('#^https?://#i', $site)) {
                $site = 'https://' . $site;
            }
            $contact .= '<div class="contact"><span class="contact__label">Website</span><span><a href="' . $e($site) . '" rel="noopener nofollow">' . $e($site) . '</a></span></div>';
        }
        if ((string) ($profile['opening_hours'] ?? '') !== '') {
            $contact .= '<div class="contact"><span class="contact__label">Opening hours</span><span>' . $e($profile['opening_hours']) . '</span></div>';
        }

        $actions = '<a class="button button--primary" href="' . $e($appUrl . '/business') . '">Open in JiSo</a>';
        if ((string) $view['wa_link'] !== '') {
            $actions .= '<a class="button" href="' . $e($view['wa_link']) . '" rel="noopener nofollow">Chat on WhatsApp</a>';
        }

        $image = '';
        $cover = (int) ($profile['cover_media_id'] ?? 0);
        $logo = (int) ($profile['logo_media_id'] ?? 0);
        if ($cover > 0 || $logo > 0) {
            $src = $cover > 0 ? $cover : $logo;
            $image = '<img class="cover" src="' . $e($appUrl . '/api/v1/media/' . $src . '/file') . '" alt="' . $e($name) . '">';
        }

        $snippet = (string) ($view['snippet'] ?? '');

        return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . $e($name . ($tagline !== '' ? ' - ' . $tagline : '')) . '</title>
<meta name="description" content="' . $e($description) . '">
<meta property="og:type" content="profile">
<meta property="og:site_name" content="JiSo">
<meta property="og:title" content="' . $e($name) . '">
<meta property="og:description" content="' . $e($description) . '">
<meta property="og:url" content="' . $e($pageUrl) . '">
' . ($image !== '' ? '<meta property="og:image" content="' . $e($appUrl . '/api/v1/media/' . $src . '/file') . '">' : '') . '
<meta name="twitter:card" content="summary_large_image">
<link rel="canonical" href="' . $e($pageUrl) . '">
<style>
:root { color-scheme: light dark; }
* { box-sizing: border-box; }
body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f4f5f7; color: #1f2328; line-height: 1.55; }
.page { max-width: 720px; margin: 0 auto; padding: 0 0 64px; }
.cover { width: 100%; height: 190px; object-fit: cover; display: block; background: #dfe3e8; }
.header { background: #fff; padding: 24px 20px; border-bottom: 1px solid #e3e6ea; }
.header h1 { margin: 0; font-size: 24px; }
.header p { margin: 4px 0 0; color: #57606a; }
.badge { display: inline-block; margin-top: 10px; padding: 2px 10px; border-radius: 999px; background: #e7f3ec; color: #1a7f4b; font-size: 12px; font-weight: 600; }
.section { background: #fff; margin: 16px 12px; padding: 20px; border-radius: 14px; box-shadow: 0 1px 2px rgba(16,22,26,.06); }
.section h2 { margin: 0 0 12px; font-size: 17px; }
.actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 16px; }
.button { display: inline-block; padding: 10px 18px; border-radius: 999px; background: #eef1f4; color: #1f2328; text-decoration: none; font-weight: 600; font-size: 15px; }
.button--primary { background: #25d366; color: #062e16; }
ul { list-style: none; margin: 0; padding: 0; }
.product, .work { padding: 12px 0; border-bottom: 1px solid #eef0f2; }
.product:last-child, .work:last-child { border-bottom: 0; }
.product__name { font-weight: 600; }
.product__price { color: #1a7f4b; font-weight: 600; font-size: 14px; }
.product__note, .work__note { color: #57606a; font-size: 14px; }
.product--empty, .work--empty { color: #57606a; }
.contact { display: flex; gap: 12px; padding: 6px 0; font-size: 15px; }
.contact__label { width: 110px; flex: none; color: #57606a; font-size: 13px; text-transform: uppercase; letter-spacing: .04em; }
.footer { text-align: center; color: #8b949e; font-size: 13px; padding: 24px 16px; }
.footer a { color: #57606a; }
@media (prefers-color-scheme: dark) {
  body { background: #111214; color: #e6edf3; }
  .header, .section { background: #1b1d21; border-color: #2b2e33; box-shadow: none; }
  .header p, .product__note, .work__note, .contact__label, .product--empty, .work--empty { color: #9aa4b2; }
  .product, .work { border-color: #2b2e33; }
  .button { background: #26292e; color: #e6edf3; }
  .badge { background: #123a26; color: #6ee7a8; }
}
</style>
' . ($snippet !== '' ? $snippet . "\n" : '') . '</head>
<body>
<div class="page">
' . $image . '
<header class="header">
<h1>' . $e($name) . '</h1>
<p>' . $e($tagline) . '</p>
<span class="badge">Verified business on JiSo</span>
</header>

<section class="section">
<h2>About</h2>
<p>' . $e($profile['description'] ?? 'This business has not written about itself yet.') . '</p>
<div class="actions">' . $actions . '</div>
</section>

' . ($contact !== '' ? '<section class="section"><h2>Contact</h2>' . $contact . '</section>' : '') . '

<section class="section">
<h2>Catalogue</h2>
<ul>' . $rows . '</ul>
</section>

<section class="section">
<h2>Our work</h2>
<ul>' . $work . '</ul>
</section>

<footer class="footer">
Published on <a href="' . $e($appUrl) . '">JiSo</a>. The catalogue and the prices are set by the business itself.
</footer>
</div>
</body>
</html>';
    }
}
