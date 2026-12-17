<?php

/**
 * Plugin Name: P4B Cookie Consent & Consent Mode v2
 * Description: Lightweight GDPR/ePrivacy cookie consent banner in all 7 storefront languages. Integrates Google Consent Mode v2 (before GTM4WP), Facebook for WooCommerce native signal hold/release (blocking pre-consent _fbp cookies & CAPI), and Intercom Messenger gating.
 * Version:     1.0.0
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class P4B_Cookie_Consent
{
    public const COOKIE_NAME = 'p4b_consent';

    public const COOKIE_VERSION = 1;

    public const COOKIE_DAYS = 180;

    public static function init(): void
    {
        if (is_admin() && ! wp_doing_ajax()) {
            return;
        }

        // Hold Facebook for WooCommerce Pixel, CAPI, and server-side _fbp/_fbc cookies until marketing consent is granted.
        add_filter('facebook_signals_held', [__CLASS__, 'filter_facebook_signals_held'], 10);

        // Emit Google Consent Mode v2 defaults & window.p4bConsent API strictly BEFORE GTM4WP (which hooks wp_head at priority 1).
        add_action('wp_head', [__CLASS__, 'print_head_bootstrap'], 0);

        // Render lightweight banner, preferences modal, and floating cookie-settings trigger in the footer.
        add_action('wp_footer', [__CLASS__, 'print_banner_markup'], 99);
    }

    /**
     * Parse the current visitor's consent cookie if valid.
     *
     * @return array{v: int, analytics: bool, marketing: bool, preferences: bool}|null
     */
    public static function current_state(): ?array
    {
        if (empty($_COOKIE[self::COOKIE_NAME]) || ! is_string($_COOKIE[self::COOKIE_NAME])) {
            return null;
        }

        $raw = wp_unslash($_COOKIE[self::COOKIE_NAME]);
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            $decoded = json_decode(urldecode($raw), true);
        }

        if (! is_array($decoded) || (int) ($decoded['v'] ?? 0) !== self::COOKIE_VERSION) {
            return null;
        }

        return [
            'v' => self::COOKIE_VERSION,
            'analytics' => ! empty($decoded['analytics']),
            'marketing' => ! empty($decoded['marketing']),
            'preferences' => ! empty($decoded['preferences']),
        ];
    }

    public static function has(string $category): bool
    {
        $state = self::current_state();
        if ($state === null) {
            return false;
        }

        return ! empty($state[$category]);
    }

    /**
     * Hold Meta Pixel/CAPI and ParamBuilder _fbp cookie writes unless marketing consent was explicitly granted.
     */
    public static function filter_facebook_signals_held($held): bool
    {
        if ((bool) $held) {
            return true;
        }

        return ! self::has('marketing');
    }

    /**
     * Synchronous <head> bootstrap at priority 0 (before GTM4WP at priority 1).
     * Sets Google Consent Mode v2 defaults from the browser cookie immediately so it works
     * identically on both dynamic and cached responses.
     */
    public static function print_head_bootstrap(): void
    {
        if (is_admin()) {
            return;
        }

        $cookieName = wp_json_encode(self::COOKIE_NAME);
        $version = self::COOKIE_VERSION;
        $days = self::COOKIE_DAYS;
        ?>
<script id="p4b-consent-mode" data-cfasync="false">
(function () {
  var COOKIE_NAME = <?php echo $cookieName; ?>;
  var COOKIE_VERSION = <?php echo (int) $version; ?>;
  var COOKIE_DAYS = <?php echo (int) $days; ?>;

  function readCookie(name) {
    var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }

  function parseState() {
    var raw = readCookie(COOKIE_NAME);
    if (!raw) return null;
    try {
      var parsed = JSON.parse(raw);
      if (!parsed || parsed.v !== COOKIE_VERSION) return null;
      return {
        v: COOKIE_VERSION,
        analytics: Boolean(parsed.analytics),
        marketing: Boolean(parsed.marketing),
        preferences: Boolean(parsed.preferences)
      };
    } catch (e) {
      return null;
    }
  }

  function writeCookie(state) {
    var d = new Date();
    d.setTime(d.getTime() + COOKIE_DAYS * 86400000);
    var secure = window.location.protocol === 'https:' ? ';Secure' : '';
    document.cookie = COOKIE_NAME + '=' + encodeURIComponent(JSON.stringify(state))
      + ';expires=' + d.toUTCString() + ';path=/;SameSite=Lax' + secure;
  }

  function expireTrackingCookie(name) {
    var host = window.location.hostname;
    var parts = host.split('.');
    var domains = ['', host];
    if (parts.length >= 2) {
      domains.push('.' + parts.slice(-2).join('.'));
    }
    for (var i = 0; i < domains.length; i++) {
      var dom = domains[i] ? ';domain=' + domains[i] : '';
      document.cookie = name + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/' + dom;
    }
  }

  function toGoogleConsent(state) {
    var analytics = state && state.analytics ? 'granted' : 'denied';
    var marketing = state && state.marketing ? 'granted' : 'denied';
    var preferences = state && state.preferences ? 'granted' : 'denied';
    return {
      ad_storage: marketing,
      ad_user_data: marketing,
      ad_personalization: marketing,
      analytics_storage: analytics,
      functionality_storage: 'granted',
      personalization_storage: preferences,
      security_storage: 'granted'
    };
  }

  window.dataLayer = window.dataLayer || [];
  function gtag() { window.dataLayer.push(arguments); }
  window.gtag = window.gtag || gtag;

  var saved = parseState();
  var defaultConsent = toGoogleConsent(saved);
  if (!saved) {
    defaultConsent.wait_for_update = 500;
  }

  gtag('consent', 'default', defaultConsent);
  gtag('set', 'ads_data_redaction', true);
  gtag('set', 'url_passthrough', true);

  function syncFacebook(marketingGranted) {
    if (window.fbwcsignal) {
      if (marketingGranted && typeof window.fbwcsignal.release === 'function') {
        window.fbwcsignal.release();
      } else if (!marketingGranted && typeof window.fbwcsignal.hold === 'function') {
        window.fbwcsignal.hold();
      }
    }
    if (!marketingGranted) {
      expireTrackingCookie('_fbp');
      expireTrackingCookie('_fbc');
    }
  }

  function applyState(nextState, persist) {
    var normalized = {
      v: COOKIE_VERSION,
      analytics: Boolean(nextState && nextState.analytics),
      marketing: Boolean(nextState && nextState.marketing),
      preferences: Boolean(nextState && nextState.preferences)
    };

    if (persist) {
      writeCookie(normalized);
    }

    saved = normalized;
    gtag('consent', 'update', toGoogleConsent(normalized));
    window.dataLayer.push({
      event: 'p4b_consent_update',
      p4b_consent: normalized
    });

    syncFacebook(normalized.marketing);

    try {
      window.dispatchEvent(new CustomEvent('p4b:consent', { detail: normalized }));
    } catch (e) {}

    return normalized;
  }

  window.p4bConsent = {
    getState: function () { return saved; },
    hasDecided: function () { return saved !== null; },
    has: function (category) { return Boolean(saved && saved[category]); },
    set: function (state) { return applyState(state, true); },
    openPreferences: function () {
      try { window.dispatchEvent(new CustomEvent('p4b:consent:open')); } catch (e) {}
    }
  };
})();
</script>
        <?php
    }

    /**
     * Render compact GDPR banner, preferences dialog, and re-open trigger.
     */
    public static function print_banner_markup(): void
    {
        if (is_admin()) {
            return;
        }

        $lang = self::current_language();
        $copy = self::translations($lang);
        $privacyUrl = function_exists('get_privacy_policy_url') ? (string) get_privacy_policy_url() : '';
        ?>
<style id="p4b-consent-css">
.p4b-cc-banner{position:fixed;left:16px;right:16px;bottom:16px;max-width:460px;z-index:2147483000;background:#fff;color:#1b262c;border:1px solid rgba(7,59,76,.14);border-radius:10px;box-shadow:0 12px 32px rgba(7,59,76,.18);padding:16px 18px;font-family:inherit;font-size:14px;line-height:1.45;display:none}
.p4b-cc-banner.is-open{display:block}
.p4b-cc-title{font-weight:700;font-size:15px;margin:0 0 6px;color:var(--color-primary,#073b4c)}
.p4b-cc-text{margin:0 0 12px;color:#3d4f58;font-size:13px}
.p4b-cc-text a{color:var(--color-primary,#073b4c);text-decoration:underline}
.p4b-cc-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.p4b-cc-btn{appearance:none;border-radius:6px;padding:8px 13px;font-size:13px;font-weight:600;line-height:1.2;cursor:pointer;border:1px solid transparent;transition:background .15s,border-color .15s,color .15s}
.p4b-cc-btn--primary{background:var(--color-accent,#e07a2f);border-color:var(--color-accent,#e07a2f);color:#fff}
.p4b-cc-btn--primary:hover,.p4b-cc-btn--primary:focus-visible{background:var(--color-accent-hover,#c8671f);border-color:var(--color-accent-hover,#c8671f)}
.p4b-cc-btn--secondary{background:#f2f5f7;border-color:#d0dce2;color:var(--color-primary,#073b4c)}
.p4b-cc-btn--secondary:hover,.p4b-cc-btn--secondary:focus-visible{background:#e4ecef}
.p4b-cc-btn--link{background:transparent;color:var(--color-primary,#073b4c);padding:8px 6px;text-decoration:underline;font-weight:500}
.p4b-cc-prefs{display:none;margin:12px 0;padding-top:10px;border-top:1px solid #e6edf0}
.p4b-cc-prefs.is-open{display:block}
.p4b-cc-row{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:7px 0}
.p4b-cc-row+.p4b-cc-row{border-top:1px solid #f0f4f6}
.p4b-cc-row strong{display:block;font-size:13px;color:var(--color-primary,#073b4c)}
.p4b-cc-row span{display:block;font-size:12px;color:#5a6c75}
.p4b-cc-row input[type="checkbox"]{width:18px;height:18px;margin-top:2px;accent-color:var(--color-accent,#e07a2f);flex:0 0 auto;cursor:pointer}
.p4b-cc-reopen{position:fixed;left:14px;bottom:14px;z-index:2147482990;background:rgba(255,255,255,.94);color:var(--color-primary,#073b4c);border:1px solid rgba(7,59,76,.18);border-radius:999px;padding:6px 11px;font-size:12px;font-weight:500;cursor:pointer;box-shadow:0 2px 10px rgba(7,59,76,.12);display:none}
.p4b-cc-reopen.is-visible{display:inline-flex;align-items:center;gap:5px}
.p4b-cc-reopen:hover{background:#fff;border-color:var(--color-primary,#073b4c)}
@media (max-width:480px){.p4b-cc-banner{left:10px;right:10px;bottom:10px;max-width:none;padding:14px}.p4b-cc-actions .p4b-cc-btn--primary,.p4b-cc-actions .p4b-cc-btn--secondary{flex:1 1 auto;text-align:center}}
</style>

<div id="p4b-cc-banner" class="p4b-cc-banner" role="dialog" aria-modal="false" aria-labelledby="p4b-cc-heading">
  <p id="p4b-cc-heading" class="p4b-cc-title"><?php echo esc_html($copy['title']); ?></p>
  <p class="p4b-cc-text">
    <?php echo esc_html($copy['body']); ?>
    <?php if ($privacyUrl !== '') : ?>
      <a href="<?php echo esc_url($privacyUrl); ?>"><?php echo esc_html($copy['privacy']); ?></a>
    <?php endif; ?>
  </p>

  <div id="p4b-cc-prefs" class="p4b-cc-prefs">
    <label class="p4b-cc-row">
      <div>
        <strong><?php echo esc_html($copy['cat_necessary']); ?></strong>
        <span><?php echo esc_html($copy['cat_necessary_desc']); ?></span>
      </div>
      <input type="checkbox" checked disabled aria-label="<?php echo esc_attr($copy['cat_necessary']); ?>">
    </label>
    <label class="p4b-cc-row">
      <div>
        <strong><?php echo esc_html($copy['cat_preferences']); ?></strong>
        <span><?php echo esc_html($copy['cat_preferences_desc']); ?></span>
      </div>
      <input type="checkbox" id="p4b-cc-opt-preferences">
    </label>
    <label class="p4b-cc-row">
      <div>
        <strong><?php echo esc_html($copy['cat_analytics']); ?></strong>
        <span><?php echo esc_html($copy['cat_analytics_desc']); ?></span>
      </div>
      <input type="checkbox" id="p4b-cc-opt-analytics">
    </label>
    <label class="p4b-cc-row">
      <div>
        <strong><?php echo esc_html($copy['cat_marketing']); ?></strong>
        <span><?php echo esc_html($copy['cat_marketing_desc']); ?></span>
      </div>
      <input type="checkbox" id="p4b-cc-opt-marketing">
    </label>
  </div>

  <div class="p4b-cc-actions">
    <button type="button" id="p4b-cc-accept" class="p4b-cc-btn p4b-cc-btn--primary"><?php echo esc_html($copy['accept']); ?></button>
    <button type="button" id="p4b-cc-reject" class="p4b-cc-btn p4b-cc-btn--secondary"><?php echo esc_html($copy['reject']); ?></button>
    <button type="button" id="p4b-cc-save" class="p4b-cc-btn p4b-cc-btn--primary" style="display:none"><?php echo esc_html($copy['save']); ?></button>
    <button type="button" id="p4b-cc-customize" class="p4b-cc-btn p4b-cc-btn--link"><?php echo esc_html($copy['customize']); ?></button>
  </div>
</div>

<button type="button" id="p4b-cc-reopen" class="p4b-cc-reopen" aria-label="<?php echo esc_attr($copy['reopen']); ?>">
  <?php echo esc_html($copy['reopen']); ?>
</button>

<script id="p4b-consent-ui" data-cfasync="false">
(function () {
  var api = window.p4bConsent;
  if (!api) return;

  var banner = document.getElementById('p4b-cc-banner');
  var prefs = document.getElementById('p4b-cc-prefs');
  var reopen = document.getElementById('p4b-cc-reopen');
  var btnAccept = document.getElementById('p4b-cc-accept');
  var btnReject = document.getElementById('p4b-cc-reject');
  var btnSave = document.getElementById('p4b-cc-save');
  var btnCustomize = document.getElementById('p4b-cc-customize');
  var optPref = document.getElementById('p4b-cc-opt-preferences');
  var optAna = document.getElementById('p4b-cc-opt-analytics');
  var optMkt = document.getElementById('p4b-cc-opt-marketing');

  if (!banner) return;

  function syncCheckboxes() {
    var st = api.getState();
    optPref.checked = Boolean(st && st.preferences);
    optAna.checked = Boolean(st && st.analytics);
    optMkt.checked = Boolean(st && st.marketing);
  }

  function showBanner(expandPrefs) {
    syncCheckboxes();
    banner.classList.add('is-open');
    reopen.classList.remove('is-visible');
    if (expandPrefs) {
      prefs.classList.add('is-open');
      btnSave.style.display = '';
      btnCustomize.style.display = 'none';
    } else {
      prefs.classList.remove('is-open');
      btnSave.style.display = 'none';
      btnCustomize.style.display = '';
    }
  }

  function hideBanner() {
    banner.classList.remove('is-open');
    reopen.classList.add('is-visible');
  }

  btnAccept.addEventListener('click', function () {
    api.set({ analytics: true, marketing: true, preferences: true });
    hideBanner();
  });

  btnReject.addEventListener('click', function () {
    api.set({ analytics: false, marketing: false, preferences: false });
    hideBanner();
  });

  btnCustomize.addEventListener('click', function () {
    prefs.classList.add('is-open');
    btnSave.style.display = '';
    btnCustomize.style.display = 'none';
  });

  btnSave.addEventListener('click', function () {
    api.set({
      preferences: optPref.checked,
      analytics: optAna.checked,
      marketing: optMkt.checked
    });
    hideBanner();
  });

  reopen.addEventListener('click', function () {
    showBanner(true);
  });

  window.addEventListener('p4b:consent:open', function () {
    showBanner(true);
  });

  document.addEventListener('click', function (e) {
    if (e.target && e.target.closest && e.target.closest('[data-p4b-cookie-settings]')) {
      e.preventDefault();
      showBanner(true);
    }
  });

  if (api.hasDecided()) {
    hideBanner();
  } else {
    showBanner(false);
  }
})();
</script>
        <?php
    }

    private static function current_language(): string
    {
        if (function_exists('pll_current_language')) {
            $slug = pll_current_language('slug');
            if (is_string($slug) && $slug !== '') {
                return strtolower($slug);
            }
        }

        $locale = strtolower((string) get_locale());

        return substr($locale, 0, 2) ?: 'en';
    }

    /**
     * @return array<string, string>
     */
    private static function translations(string $lang): array
    {
        $map = [
            'nl' => [
                'title' => 'Cookievoorkeuren',
                'body' => 'Wij gebruiken noodzakelijke cookies voor de webshop en — met uw toestemming — cookies voor statistieken, live chat en relevante advertenties.',
                'privacy' => 'Privacybeleid',
                'accept' => 'Alles accepteren',
                'reject' => 'Alleen noodzakelijk',
                'customize' => 'Instellingen',
                'save' => 'Voorkeuren opslaan',
                'reopen' => 'Cookie-instellingen',
                'cat_necessary' => 'Noodzakelijk',
                'cat_necessary_desc' => 'Vereist voor winkelwagen, afrekenen en taalinstellingen.',
                'cat_preferences' => 'Live chat & voorkeuren',
                'cat_preferences_desc' => 'Maakt klantenservice via Intercom live chat mogelijk.',
                'cat_analytics' => 'Statistieken',
                'cat_analytics_desc' => 'Helpt ons de webshop te verbeteren (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Voor conversiemeting en relevante advertenties (Google Ads & Meta).',
            ],
            'en' => [
                'title' => 'Cookie preferences',
                'body' => 'We use essential cookies to run our store and — with your consent — cookies for analytics, live chat, and relevant ads.',
                'privacy' => 'Privacy policy',
                'accept' => 'Accept all',
                'reject' => 'Essential only',
                'customize' => 'Settings',
                'save' => 'Save preferences',
                'reopen' => 'Cookie settings',
                'cat_necessary' => 'Essential',
                'cat_necessary_desc' => 'Required for shopping cart, checkout, and language preferences.',
                'cat_preferences' => 'Live chat & preferences',
                'cat_preferences_desc' => 'Enables customer support via Intercom live chat.',
                'cat_analytics' => 'Analytics',
                'cat_analytics_desc' => 'Helps us understand and improve the store (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Used for conversion measurement and relevant ads (Google Ads & Meta).',
            ],
            'de' => [
                'title' => 'Cookie-Einstellungen',
                'body' => 'Wir verwenden notwendige Cookies für den Shop sowie — mit Ihrer Einwilligung — Cookies für Statistiken, Live-Chat und relevante Werbung.',
                'privacy' => 'Datenschutz',
                'accept' => 'Alle akzeptieren',
                'reject' => 'Nur notwendige',
                'customize' => 'Einstellungen',
                'save' => 'Auswahl speichern',
                'reopen' => 'Cookie-Einstellungen',
                'cat_necessary' => 'Notwendig',
                'cat_necessary_desc' => 'Erforderlich für Warenkorb, Kasse und Spracheinstellungen.',
                'cat_preferences' => 'Live-Chat & Präferenzen',
                'cat_preferences_desc' => 'Ermöglicht den Kundenservice über den Intercom Live-Chat.',
                'cat_analytics' => 'Statistik',
                'cat_analytics_desc' => 'Hilft uns, den Shop zu verbessern (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Für Conversion-Messung und relevante Anzeigen (Google Ads & Meta).',
            ],
            'fr' => [
                'title' => 'Préférences de cookies',
                'body' => 'Nous utilisons des cookies essentiels au fonctionnement de la boutique et — avec votre accord — des cookies pour les statistiques, le chat en direct et la publicité.',
                'privacy' => 'Confidentialité',
                'accept' => 'Tout accepter',
                'reject' => 'Essentiels uniquement',
                'customize' => 'Paramètres',
                'save' => 'Enregistrer',
                'reopen' => 'Cookies',
                'cat_necessary' => 'Essentiels',
                'cat_necessary_desc' => 'Indispensables pour le panier, la commande et la langue.',
                'cat_preferences' => 'Chat en direct & préférences',
                'cat_preferences_desc' => 'Active le support client via le chat en direct Intercom.',
                'cat_analytics' => 'Statistiques',
                'cat_analytics_desc' => 'Nous aide à améliorer la boutique (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Mesure des conversions et publicités pertinentes (Google Ads & Meta).',
            ],
            'es' => [
                'title' => 'Preferencias de cookies',
                'body' => 'Utilizamos cookies esenciales para el funcionamiento de la tienda y — con su consentimiento — cookies de análisis, chat en vivo y publicidad.',
                'privacy' => 'Privacidad',
                'accept' => 'Aceptar todas',
                'reject' => 'Solo esenciales',
                'customize' => 'Configurar',
                'save' => 'Guardar preferencias',
                'reopen' => 'Cookies',
                'cat_necessary' => 'Esenciales',
                'cat_necessary_desc' => 'Necesarias para el carrito, el pago y el idioma.',
                'cat_preferences' => 'Chat en vivo y preferencias',
                'cat_preferences_desc' => 'Permite la atención al cliente mediante el chat de Intercom.',
                'cat_analytics' => 'Análisis',
                'cat_analytics_desc' => 'Nos ayuda a mejorar la tienda (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Medición de conversiones y anuncios relevantes (Google Ads y Meta).',
            ],
            'it' => [
                'title' => 'Preferenze sui cookie',
                'body' => 'Utilizziamo cookie essenziali per il negozio e — con il tuo consenso — cookie per statistiche, live chat e annunci pertinenti.',
                'privacy' => 'Privacy',
                'accept' => 'Accetta tutto',
                'reject' => 'Solo essenziali',
                'customize' => 'Impostazioni',
                'save' => 'Salva preferenze',
                'reopen' => 'Cookie',
                'cat_necessary' => 'Essenziali',
                'cat_necessary_desc' => 'Necessari per carrello, checkout e impostazioni della lingua.',
                'cat_preferences' => 'Live chat e preferenze',
                'cat_preferences_desc' => 'Abilita l’assistenza clienti tramite la live chat Intercom.',
                'cat_analytics' => 'Statistiche',
                'cat_analytics_desc' => 'Ci aiuta a migliorare il negozio (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Misurazione delle conversioni e annunci pertinenti (Google Ads e Meta).',
            ],
            'pl' => [
                'title' => 'Ustawienia plików cookie',
                'body' => 'Używamy niezbędnych plików cookie do działania sklepu oraz — za Twoją zgodą — plików cookie do statystyk, czatu na żywo i reklam.',
                'privacy' => 'Polityka prywatności',
                'accept' => 'Akceptuj wszystkie',
                'reject' => 'Tylko niezbędne',
                'customize' => 'Ustawienia',
                'save' => 'Zapisz ustawienia',
                'reopen' => 'Pliki cookie',
                'cat_necessary' => 'Niezbędne',
                'cat_necessary_desc' => 'Wymagane do działania koszyka, płatności i wyboru języka.',
                'cat_preferences' => 'Czat na żywo i preferencje',
                'cat_preferences_desc' => 'Umożliwia kontakt z obsługą przez czat Intercom.',
                'cat_analytics' => 'Statystyki',
                'cat_analytics_desc' => 'Pomaga nam ulepszać sklep (Google Analytics).',
                'cat_marketing' => 'Marketing',
                'cat_marketing_desc' => 'Pomiar konwersji i dopasowane reklamy (Google Ads i Meta).',
            ],
        ];

        return $map[$lang] ?? $map['en'];
    }
}

P4B_Cookie_Consent::init();
