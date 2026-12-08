<?php

namespace StJulians\PaymentLinks\PublicPage;

use StJulians\PaymentLinks\Plugin;

/**
 * Minimal standalone page in the club's colours (rosemary / gold from the design system).
 * Used for the member payment page and the local sandbox checkout. Loads no third-party assets.
 */
final class Layout
{
    public static function send(string $title, string $bodyHtml, int $status = 200): void
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        // The URL carries a bearer token: never leak it to other sites.
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        $club = esc_html(Plugin::clubName());
        $titleEsc = esc_html($title);
        echo <<<HTML
<!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{$titleEsc} – {$club}</title>
<style>
  :root { --rosemary:#668077; --rosemary-dark:#5b7369; --gold:#ae9a64; --ink:#204232; --white:#fff; }
  * { box-sizing:border-box; }
  body { margin:0; min-height:100vh; background:var(--rosemary-dark); color:var(--white);
         font:16px/1.5 Montserrat, "Helvetica Neue", Arial, sans-serif; }
  header { background:var(--rosemary); padding:28px 20px; text-align:center; }
  header .club { font-family:"EB Garamond", Georgia, serif; font-size:26px; font-weight:500; letter-spacing:.01em; }
  main { max-width:560px; margin:40px auto; padding:0 20px; }
  h1 { font-family:"EB Garamond", Georgia, serif; font-weight:500; font-size:30px; margin:0 0 24px; }
  dl { margin:0 0 28px; }
  .row { display:flex; justify-content:space-between; gap:16px; padding:14px 0; border-bottom:1px solid rgba(255,255,255,.5); }
  .row dt { margin:0; } .row dd { margin:0; text-align:right; font-weight:500; }
  .amount dd { font-family:"EB Garamond", Georgia, serif; font-size:26px; }
  .button { display:inline-block; background:var(--white); color:var(--ink); border:0; padding:14px 22px;
            font:500 16px Montserrat, "Helvetica Neue", Arial, sans-serif; text-decoration:none; cursor:pointer; }
  .button:focus-visible { outline:3px solid var(--gold); outline-offset:3px; }
  .note { font-size:13px; color:rgba(255,255,255,.8); margin-top:24px; }
  .banner { background:var(--gold); color:var(--ink); padding:10px 14px; margin-bottom:24px; font-weight:500; }
  .status { background:rgba(255,255,255,.12); padding:16px 18px; }
</style>
</head>
<body>
<header><div class="club">{$club}</div></header>
<main>
{$bodyHtml}
</main>
</body>
</html>
HTML;
        exit;
    }
}
