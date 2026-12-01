<?php
declare(strict_types=1);

namespace flexext\cookieconsent;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\web\Response as CraftResponse;
use craft\web\UrlManager;
use flexext\cookieconsent\models\Settings;
use yii\base\Event;
use yii\web\Response;

/**
 * Cookie Consent & Google Consent Mode v2 for Craft CMS 4 & 5.
 * Native Craft Editions:
 *   - lite (Free): GDPR Banner (3 layouts), 4 categories, Google Consent Mode v2, WCAG 2.2 AA
 *   - pro  (Paid): Prior Script/Iframe Blocker, SHA-256 GDPR Audit Ledger + CSV Export, Policy Versioning
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const VERSION = '1.0.0';
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    public function init(): void
    {
        parent::init();

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function (RegisterUrlRulesEvent $event): void {
                $event->rules['cookie-consent-gcm'] = 'cookie-consent-gcm/consent/dashboard';
                $event->rules['cookie-consent-gcm/export-csv'] = 'cookie-consent-gcm/consent/export-csv';
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            static function (RegisterUrlRulesEvent $event): void {
                $event->rules['cookie-consent-gcm/log'] = 'cookie-consent-gcm/consent/log';
            }
        );

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }

        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            Event::on(
                CraftResponse::class,
                Response::EVENT_AFTER_PREPARE,
                [$this, 'injectConsentAssets']
            );
        }
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        if ($item !== null) {
            $item['label'] = 'Cookie Consent';
            $item['url'] = 'cookie-consent-gcm';
        }
        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('cookie-consent-gcm/settings', [
            'plugin'   => $this,
            'settings' => $this->getSettings(),
            'isPro'    => $this->is(self::EDITION_PRO),
            'cpUrl'    => UrlHelper::cpUrl('cookie-consent-gcm'),
        ]);
    }

    public function injectConsentAssets(Event $event): void
    {
        /** @var CraftResponse $response */
        $response = $event->sender;
        if ($response->format !== Response::FORMAT_HTML || !is_string($response->data) || $response->data === '') {
            return;
        }

        $settings = $this->getSettings();
        if (!$settings->enabled) {
            return;
        }

        $html = $response->data;
        if (stripos($html, '</head>') === false || stripos($html, '</body>') === false) {
            return;
        }

        $isPro = $this->is(self::EDITION_PRO);

        // 1. Google Consent Mode v2 default-denied head snippet (fires BEFORE gtag / GTM)
        if ($settings->enableGcmV2) {
            $gcmHead = "<script data-flx-gcm=\"1\">"
                . "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
                . "gtag('consent','default',{ad_storage:'denied',analytics_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',functionality_storage:'granted',security_storage:'granted',wait_for_update:500});"
                . "</script>";
            $html = preg_replace('/<head(\s[^>]*)?>/i', '$0' . "\n" . $gcmHead, $html, 1) ?? $html;
        }

        // 2. Pro Prior Script Blocker: rewrites matching analytics/marketing script tags to type="text/plain"
        if ($isPro && $settings->enableScriptBlocker && trim($settings->blockedPatterns) !== '') {
            $rawPatterns = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $settings->blockedPatterns) ?: []));
            $rules = [];
            foreach ($rawPatterns as $rp) {
                $cat = 'analytics';
                $frag = $rp;
                if (str_contains($rp, '|')) {
                    [$prefix, $rest] = explode('|', $rp, 2);
                    $prefix = strtolower(trim($prefix));
                    if (in_array($prefix, ['analytics', 'marketing', 'preferences'], true)) {
                        $cat = $prefix;
                    }
                    $frag = trim($rest);
                }
                if ($frag !== '') {
                    $rules[] = ['category' => $cat, 'pattern' => $frag];
                }
            }
            if (!empty($rules)) {
                $html = preg_replace_callback(
                    '/<script\b([^>]*\bsrc=["\']([^"\']+)["\'][^>]*)>/i',
                    static function (array $m) use ($rules): string {
                        $attrs = $m[1];
                        $src = $m[2];
                        if (stripos($attrs, 'data-flx-gcm') !== false || stripos($attrs, 'data-flx-consent') !== false) {
                            return $m[0];
                        }
                        foreach ($rules as $rule) {
                            if (stripos($src, $rule['pattern']) !== false) {
                                $cleanAttrs = preg_replace('/\btype=["\'][^"\']*["\']/i', '', $attrs) ?? $attrs;
                                return '<script type="text/plain" data-flx-consent="' . $rule['category'] . '"' . $cleanAttrs . '>';
                            }
                        }
                        return $m[0];
                    },
                    $html
                ) ?? $html;
            }
        }

        // 3. Inject lightweight WCAG 2.2 AA Banner + Preferences Modal before </body>
        $safePrivacyUrl = preg_match('/^(?:\/|https?:\/\/)/i', trim($settings->privacyUrl)) ? trim($settings->privacyUrl) : '';
        $config = [
            'layout'        => $settings->layout,
            'theme'         => $settings->bannerTheme === 'light' ? 'light' : 'dark',
            'policyVersion' => $settings->policyVersion,
            'privacyUrl'    => $safePrivacyUrl,
            'gcmV2'         => (bool)$settings->enableGcmV2,
            'logAudit'      => $isPro && (bool)$settings->enableAuditLog,
            'logEndpoint'   => UrlHelper::siteUrl('cookie-consent-gcm/log'),
            'csrfName'      => Craft::$app->getConfig()->getGeneral()->csrfTokenName,
            'csrfToken'     => Craft::$app->getRequest()->getCsrfToken(),
            'title'         => $settings->bannerTitle,
            'body'          => $settings->bannerText,
        ];
        $cfgJson = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $widget = $this->renderBannerHtml($cfgJson ?: '{}', $config['theme']);
        $html = preg_replace('/<\/body>/i', $widget . "\n</body>", $html, 1) ?? $html;
        $response->data = $html;
    }

    private function renderBannerHtml(string $cfgJson, string $theme = 'dark'): string
    {
        $themeAttr = $theme === 'light' ? 'light' : 'dark';
        return <<<HTML
<style id="flx-cc-css">
#flx-cc-root{--cc-bg:#0f172a;--cc-surface:#1e293b;--cc-fg:#f8fafc;--cc-muted:#cbd5e1;--cc-border:#334155;--cc-link:#7dd3fc;--cc-accent:#1d4ed8;--cc-accent-fg:#ffffff;--cc-sec-bg:#334155;--cc-sec-fg:#f8fafc;--cc-ring:#38bdf8;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;position:fixed;z-index:2147483000;left:0;right:0;bottom:0;pointer-events:none}
#flx-cc-root[data-theme="light"]{--cc-bg:#ffffff;--cc-surface:#f8fafc;--cc-fg:#0f172a;--cc-muted:#334155;--cc-border:#cbd5e1;--cc-link:#1d4ed8;--cc-accent:#1d4ed8;--cc-accent-fg:#ffffff;--cc-sec-bg:#e2e8f0;--cc-sec-fg:#0f172a;--cc-ring:#1d4ed8}
#flx-cc-banner{pointer-events:auto;background:var(--cc-bg);color:var(--cc-fg);border-top:2px solid var(--cc-ring);padding:18px 22px;box-shadow:0 -8px 28px rgba(0,0,0,.25);display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:14px}
#flx-cc-banner.flx-cc-card{max-width:440px;margin:18px;border:2px solid var(--cc-ring);border-radius:14px}
#flx-cc-banner.flx-cc-modal{max-width:560px;margin:0 auto 24px;border:2px solid var(--cc-ring);border-radius:14px}
.flx-cc-copy{flex:1 1 320px}.flx-cc-title{margin:0 0 4px;font-size:16px;font-weight:700;color:var(--cc-fg)}.flx-cc-text{margin:0;font-size:13.5px;line-height:1.5;color:var(--cc-muted)}.flx-cc-text a{color:var(--cc-link);text-decoration:underline}
.flx-cc-actions{display:flex;flex-wrap:wrap;gap:8px}.flx-cc-btn{padding:10px 16px;border-radius:8px;font-size:13.5px;font-weight:700;cursor:pointer;border:1px solid transparent}
.flx-cc-btn-primary{background:var(--cc-accent);color:var(--cc-accent-fg)}.flx-cc-btn-sec{background:var(--cc-sec-bg);color:var(--cc-sec-fg);border-color:var(--cc-border)}
.flx-cc-btn:focus-visible,#flx-cc-reopen:focus-visible{outline:3px solid #f59e0b;outline-offset:2px}
#flx-cc-prefs{pointer-events:auto;width:100%;max-width:540px;margin:0 auto 18px;background:var(--cc-surface);color:var(--cc-fg);border:2px solid var(--cc-ring);border-radius:14px;padding:18px;box-shadow:0 12px 32px rgba(0,0,0,.3)}
.flx-cc-cat{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--cc-border);font-size:14px;color:var(--cc-fg)}
#flx-cc-reopen{pointer-events:auto;position:fixed;left:16px;bottom:16px;background:var(--cc-bg);color:var(--cc-fg);border:2px solid var(--cc-ring);border-radius:999px;padding:8px 14px;font-size:12.5px;font-weight:700;cursor:pointer;box-shadow:0 4px 16px rgba(0,0,0,.22)}
</style>
<div id="flx-cc-root" data-theme="{$themeAttr}" data-flx-cc-cfg='{$cfgJson}'></div>
<script data-flx-consent="core">(function(){
'use strict';
var root=document.getElementById('flx-cc-root');if(!root)return;
var cfg=JSON.parse(root.getAttribute('data-flx-cc-cfg')||'{}');
var KEY='flx_craft_cc_'+String(cfg.policyVersion||'1.0');
function getSaved(){try{return JSON.parse(localStorage.getItem(KEY)||'null');}catch(e){return null;}}
function emitGcm(c){if(!cfg.gcmV2||typeof window.gtag!=='function')return;window.gtag('consent','update',{ad_storage:c.marketing?'granted':'denied',ad_user_data:c.marketing?'granted':'denied',ad_personalization:c.marketing?'granted':'denied',analytics_storage:c.analytics?'granted':'denied',functionality_storage:'granted',security_storage:'granted'});}
function unblockScripts(c){document.querySelectorAll('script[type="text/plain"][data-flx-consent]').forEach(function(el){var cat=el.getAttribute('data-flx-consent');if((cat==='analytics'&&c.analytics)||(cat==='marketing'&&c.marketing)||(cat==='preferences'&&c.preferences)){var s=document.createElement('script');Array.from(el.attributes).forEach(function(a){if(a.name!=='type'&&a.name!=='data-flx-consent')s.setAttribute(a.name,a.value);});s.textContent=el.textContent;el.parentNode.replaceChild(s,el);}});}
function logConsent(c){if(!cfg.logAudit||!cfg.logEndpoint)return;var fd=new URLSearchParams();fd.set(cfg.csrfName,cfg.csrfToken);fd.set('analytics',c.analytics?'1':'0');fd.set('marketing',c.marketing?'1':'0');fd.set('preferences',c.preferences?'1':'0');fd.set('policyVersion',cfg.policyVersion||'1.0');fetch(cfg.logEndpoint,{method:'POST',body:fd,credentials:'same-origin'}).catch(function(){});}
function save(c){try{localStorage.setItem(KEY,JSON.stringify(c));}catch(e){}emitGcm(c);unblockScripts(c);logConsent(c);renderReopen();}
function esc(s){return String(s||'').replace(/[&<>"']/g,function(m){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[m];});}
function renderReopen(){root.innerHTML='<button type="button" id="flx-cc-reopen" aria-label="Cookie Preferences">Cookie Settings</button>';document.getElementById('flx-cc-reopen').onclick=function(){renderBanner(true);};}
function renderBanner(showPrefs){
  var cls=cfg.layout==='card'?'flx-cc-card':(cfg.layout==='modal'?'flx-cc-modal':'');
  var priv=cfg.privacyUrl?' <a href="'+esc(cfg.privacyUrl)+'">Privacy Policy</a>':'';
  var cur=getSaved()||{preferences:false,analytics:false,marketing:false};
  root.innerHTML=(showPrefs?'<div id="flx-cc-prefs" role="dialog" aria-label="Cookie Preferences"><h3 class="flx-cc-title">Cookie Preferences</h3>'
    +'<div class="flx-cc-cat"><span><strong>Strictly Necessary</strong> (Always active)</span><input type="checkbox" checked disabled></div>'
    +'<div class="flx-cc-cat"><span><strong>Preferences</strong></span><input type="checkbox" id="cc-pref" '+(cur.preferences?'checked':'')+'></div>'
    +'<div class="flx-cc-cat"><span><strong>Analytics (GA4)</strong></span><input type="checkbox" id="cc-ana" '+(cur.analytics?'checked':'')+'></div>'
    +'<div class="flx-cc-cat"><span><strong>Marketing &amp; Ads</strong></span><input type="checkbox" id="cc-mkt" '+(cur.marketing?'checked':'')+'></div>'
    +'<div class="flx-cc-actions" style="margin-top:14px"><button type="button" class="flx-cc-btn flx-cc-btn-primary" id="cc-save-prefs">Save Preferences</button><button type="button" class="flx-cc-btn flx-cc-btn-sec" id="cc-reject2">Reject All</button></div></div>':'')
    +'<div id="flx-cc-banner" class="'+cls+'" role="dialog" aria-label="Cookie Consent">'
    +'<div class="flx-cc-copy"><p class="flx-cc-title">'+esc(cfg.title)+'</p><p class="flx-cc-text">'+esc(cfg.body)+priv+'</p></div>'
    +'<div class="flx-cc-actions"><button type="button" class="flx-cc-btn flx-cc-btn-sec" id="cc-custom">Customize</button><button type="button" class="flx-cc-btn flx-cc-btn-sec" id="cc-reject">Reject All</button><button type="button" class="flx-cc-btn flx-cc-btn-primary" id="cc-accept">Accept All</button></div></div>';
  document.getElementById('cc-accept').onclick=function(){save({preferences:true,analytics:true,marketing:true});};
  document.getElementById('cc-reject').onclick=function(){save({preferences:false,analytics:false,marketing:false});};
  document.getElementById('cc-custom').onclick=function(){renderBanner(!showPrefs);};
  if(showPrefs){
    document.getElementById('cc-save-prefs').onclick=function(){save({preferences:document.getElementById('cc-pref').checked,analytics:document.getElementById('cc-ana').checked,marketing:document.getElementById('cc-mkt').checked});};
    document.getElementById('cc-reject2').onclick=function(){save({preferences:false,analytics:false,marketing:false});};
  }
}
var saved=getSaved();
if(saved){emitGcm(saved);unblockScripts(saved);renderReopen();}else{renderBanner(false);}
})();</script>
HTML;
    }
}
