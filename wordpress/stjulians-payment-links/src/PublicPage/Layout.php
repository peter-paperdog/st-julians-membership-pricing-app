<?php

namespace StJulians\PaymentLinks\PublicPage;

use StJulians\PaymentLinks\Plugin;

/**
 * Standalone page in the look of the club website: white header with the club's logo, a light page and a
 * white card, dark green actions. Used for the member payment page and the local sandbox checkout.
 *
 * Loads nothing from other sites: no fonts, no scripts, and only an image from the club's own domain.
 */
final class Layout
{
    /**
     * @param int|null $refreshSeconds Reload the page after this many seconds (while a payment is confirmed).
     */
    public static function send(string $title, string $bodyHtml, int $status = 200, ?int $refreshSeconds = null, ?string $refreshUrl = null): void
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        // The URL carries a bearer token: never leak it to other sites.
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        echo self::html($title, $bodyHtml, $refreshSeconds, $refreshUrl);
        exit;
    }

    public static function html(string $title, string $bodyHtml, ?int $refreshSeconds = null, ?string $refreshUrl = null): string
    {
        $club = esc_html(Plugin::clubName());
        $titleEsc = esc_html($title);
        $home = esc_url(home_url('/'));
        $logo = self::logoUrl();
        $brand = $logo !== null
            ? '<img src="' . esc_url($logo) . '" alt="' . $club . '">'
            : '<span class="club">' . $club . '</span>';
        $refresh = $refreshSeconds !== null && $refreshUrl !== null
            ? '<meta http-equiv="refresh" content="' . (int) $refreshSeconds . ';url=' . esc_url($refreshUrl) . '">'
            : '';
        $year = esc_html(wp_date('Y'));

        return <<<HTML
<!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
{$refresh}
<title>{$titleEsc} – {$club}</title>
<style>
  :root { --green:#204232; --rosemary:#668077; --gold:#ae9a64; --line:#d5dcd9; --page:#f4f5f4; --muted:#4d5f57; }
  * { box-sizing:border-box; }
  body { margin:0; min-height:100vh; display:flex; flex-direction:column; background:var(--page); color:var(--green);
         font:16px/1.55 Montserrat, "Helvetica Neue", Arial, sans-serif; }
  header { background:#fff; border-bottom:1px solid var(--line); padding:18px 20px; text-align:center; }
  header a { display:inline-block; color:var(--green); text-decoration:none; }
  header img { display:block; height:auto; width:auto; max-height:110px; max-width:240px; margin:0 auto; }
  header .club { font-family:"EB Garamond", Georgia, serif; font-size:28px; letter-spacing:.02em; }
  main { flex:1; width:100%; max-width:600px; margin:40px auto; padding:0 16px; }
  .card { background:#fff; border-top:4px solid var(--rosemary); padding:32px 32px 28px; box-shadow:0 1px 2px rgba(32,66,50,.08); }
  h1 { font-family:"EB Garamond", Georgia, serif; font-weight:500; font-size:32px; line-height:1.2; margin:0 0 22px; }
  dl { margin:0 0 28px; border-top:1px solid var(--line); }
  .row { display:flex; justify-content:space-between; gap:16px; padding:13px 0; border-bottom:1px solid var(--line); }
  .row dt { margin:0; color:var(--muted); } .row dd { margin:0; text-align:right; font-weight:600; }
  .amount dd { font-family:"EB Garamond", Georgia, serif; font-size:28px; font-weight:500; line-height:1.1; }
  .button { display:inline-block; background:var(--green); color:#fff; border:0; padding:15px 26px; font:600 16px Montserrat, "Helvetica Neue", Arial, sans-serif;
            letter-spacing:.02em; text-decoration:none; cursor:pointer; }
  .button:hover { background:#16301f; }
  .button:focus-visible { outline:3px solid var(--gold); outline-offset:3px; }
  .note { font-size:13px; color:var(--muted); margin:22px 0 0; }
  .banner { background:#f6efd9; border-left:4px solid var(--gold); color:var(--green); padding:10px 14px; margin-bottom:22px; font-weight:500; }
  .status { background:#eef2f0; border-left:4px solid var(--rosemary); padding:14px 16px; margin:0; }
  .status.ok { border-left-color:var(--green); }
  .tick { display:inline-flex; align-items:center; justify-content:center; width:44px; height:44px; border-radius:50%; background:var(--green); color:#fff;
          font-size:24px; margin-bottom:12px; }
  footer { text-align:center; font-size:13px; color:var(--muted); padding:24px 16px 32px; }
  footer a { color:var(--green); }
  @media (max-width:480px) { .card { padding:24px 20px; } h1 { font-size:28px; } .button { width:100%; text-align:center; } }
</style>
</head>
<body>
<header><a href="{$home}">{$brand}</a></header>
<main><div class="card">
{$bodyHtml}
</div></main>
<footer>© {$year} {$club} · <a href="{$home}">Back to the club website</a><br>Card payments are handled securely by our payment provider.</footer>
</body>
</html>
HTML;
    }

    /**
     * The club's logo, from STJ_PAYLINKS_LOGO_URL, the site logo or the Enfold theme's logo setting. Only an
     * image on the site's own domain is used (the page's Content-Security-Policy allows nothing else).
     */
    /** Enfold keeps its settings in "avia_options_<theme>", with the theme name in lower case and underscores (enfold-child → enfold_child). */
    public static function aviaOption(string $theme): string
    {
        return 'avia_options_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($theme)), '_');
    }

    public static function logoUrl(): ?string
    {
        $candidates = [];
        if (defined('STJ_PAYLINKS_LOGO_URL')) {
            $candidates[] = (string) STJ_PAYLINKS_LOGO_URL;
        }
        $customLogo = (int) get_theme_mod('custom_logo');
        if ($customLogo) {
            $candidates[] = (string) wp_get_attachment_image_url($customLogo, 'full');
        }
        foreach (array_unique([self::aviaOption(get_stylesheet()), self::aviaOption(get_template())]) as $option) {
            $avia = get_option($option);
            $logo = is_array($avia) ? ($avia['avia']['logo'] ?? '') : '';
            $candidates[] = is_numeric($logo) ? (string) wp_get_attachment_image_url((int) $logo, 'full') : (string) $logo;
        }

        $siteHost = wp_parse_url(home_url('/'), PHP_URL_HOST);
        foreach ($candidates as $url) {
            if ($url !== '' && wp_parse_url($url, PHP_URL_HOST) === $siteHost) {
                return set_url_scheme($url);
            }
        }
        return null;
    }
}
