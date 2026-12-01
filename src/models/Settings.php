<?php
declare(strict_types=1);

namespace flexext\cookieconsent\models;

use craft\base\Model;

class Settings extends Model
{
    public bool $enabled = true;
    public string $layout = 'bar';
    public string $bannerTheme = 'dark';
    public bool $enableGcmV2 = true;
    public bool $enableScriptBlocker = true;
    public bool $enableAuditLog = true;
    public string $policyVersion = '1.0';
    public string $privacyUrl = '/privacy-policy';
    public string $bannerTitle = 'We Respect Your Privacy';
    public string $bannerText = 'We use essential cookies to make our site work and optional analytics or marketing cookies only with your consent.';
    public string $blockedPatterns = "analytics|googletagmanager.com\nanalytics|google-analytics.com\nmarketing|connect.facebook.net";

    protected function defineRules(): array
    {
        return [
            [['enabled', 'enableGcmV2', 'enableScriptBlocker', 'enableAuditLog'], 'boolean'],
            [['layout'], 'in', 'range' => ['bar', 'card', 'modal']],
            [['bannerTheme'], 'in', 'range' => ['dark', 'light']],
            [['policyVersion'], 'string', 'max' => 24],
            [['privacyUrl', 'bannerTitle'], 'string', 'max' => 200],
            [['privacyUrl'], 'match', 'pattern' => '/^(?:$|\/|https?:\/\/)/i', 'message' => 'Privacy Policy URL must start with /, https://, or http://.'],
            [['bannerText', 'blockedPatterns'], 'string', 'max' => 1500],
        ];
    }
}
