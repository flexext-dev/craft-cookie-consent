<?php
declare(strict_types=1);

namespace flexext\cookieconsent\controllers;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Controller;
use flexext\cookieconsent\migrations\Install;
use flexext\cookieconsent\Plugin;
use yii\web\Response;

class ConsentController extends Controller
{
    protected array|int|bool $allowAnonymous = ['log'];

    public function actionDashboard(): Response
    {
        $this->requireCpRequest();
        $plugin = Plugin::getInstance();
        $isPro = $plugin !== null && $plugin->is(Plugin::EDITION_PRO);

        $logs = [];
        $totalCount = 0;
        if (Craft::$app->getDb()->tableExists(Install::TABLE)) {
            $totalCount = (int)(new Query())->from(Install::TABLE)->count();
            $logs = (new Query())
                ->from(Install::TABLE)
                ->orderBy(['id' => SORT_DESC])
                ->limit(50)
                ->all();
        }

        return $this->renderTemplate('cookie-consent-gcm/cp/index', [
            'plugin'     => $plugin,
            'settings'   => $plugin ? $plugin->getSettings() : null,
            'isPro'      => $isPro,
            'logs'       => $logs,
            'totalCount' => $totalCount,
        ]);
    }

    public function actionLog(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        if (!$plugin || !$plugin->is(Plugin::EDITION_PRO) || !$plugin->getSettings()->enableAuditLog) {
            return $this->asJson(['ok' => false, 'reason' => 'Pro audit logging disabled']);
        }

        $req = Craft::$app->getRequest();
        $ip = (string)($req->getUserIP() ?? '');
        $ua = (string)($req->getUserAgent() ?? '');
        $salt = (string)Craft::$app->getConfig()->getGeneral()->securityKey;
        $hash = hash('sha256', $ip . '|' . $ua . '|' . date('Y-m-d') . '|' . $salt);
        $now = Db::prepareDateForDb(new \DateTime());

        Craft::$app->getDb()->createCommand()->insert(Install::TABLE, [
            'consentHash'   => $hash,
            'policyVersion' => substr((string)$req->getBodyParam('policyVersion', '1.0'), 0, 24),
            'preferences'   => (int)$req->getBodyParam('preferences', 0) === 1 ? 1 : 0,
            'analytics'     => (int)$req->getBodyParam('analytics', 0) === 1 ? 1 : 0,
            'marketing'     => (int)$req->getBodyParam('marketing', 0) === 1 ? 1 : 0,
            'dateCreated'   => $now,
            'dateUpdated'   => $now,
            'uid'           => StringHelper::UUID(),
        ])->execute();

        return $this->asJson(['ok' => true]);
    }

    public function actionExportCsv(): Response
    {
        $this->requireCpRequest();
        $plugin = Plugin::getInstance();
        if (!$plugin || !$plugin->is(Plugin::EDITION_PRO)) {
            throw new \yii\web\ForbiddenHttpException('CSV audit export requires Cookie Consent Pro edition.');
        }

        $safeCsv = static function (string $val): string {
            return preg_match('/^[=+\-@\t\r]/', $val) ? "'" . $val : $val;
        };
        $rows = (new Query())->from(Install::TABLE)->orderBy(['id' => SORT_DESC])->limit(5000)->all();
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['ID', 'Anonymized SHA-256 Hash', 'Policy Version', 'Preferences', 'Analytics', 'Marketing', 'Timestamp']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'],
                $safeCsv((string)$r['consentHash']),
                $safeCsv((string)$r['policyVersion']),
                $r['preferences'] ? 'granted' : 'denied',
                $r['analytics'] ? 'granted' : 'denied',
                $r['marketing'] ? 'granted' : 'denied',
                $safeCsv((string)$r['dateCreated']),
            ]);
        }
        rewind($out);
        $csv = stream_get_contents($out) ?: '';
        fclose($out);

        return Craft::$app->getResponse()->sendContentAsFile($csv, 'gdpr-consent-audit-log.csv', [
            'mimeType' => 'text/csv',
        ]);
    }
}
