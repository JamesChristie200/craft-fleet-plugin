<?php

namespace statuo\craftfleet;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\helpers\App;
use craft\web\ErrorHandler;
use statuo\craftfleet\services\CheckIn;
use statuo\craftfleet\services\Health;
use statuo\craftfleet\services\PageTiming;
use statuo\craftfleet\services\ReportBuilder;
use yii\base\Application;
use yii\web\Response;

class Plugin extends BasePlugin
{
    public function init()
    {
        $this->hasCpSettings = true;
        if (property_exists($this, 'hasReadOnlyCpSettings')) {
            $this->hasReadOnlyCpSettings = true;
        }

        parent::init();

        $this->setComponents([
            'reportBuilder' => ReportBuilder::class,
            'checkIn' => CheckIn::class,
            'pageTiming' => PageTiming::class,
        ]);

        $this->get('pageTiming')->register();

        $app = Craft::$app;
        if ($app instanceof \craft\web\Application) {
            if (defined(ErrorHandler::class . '::EVENT_BEFORE_HANDLE_EXCEPTION')) {
                $app->getErrorHandler()->on(ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, [Health::class, 'recordError']);
            }
            $app->on(Application::EVENT_AFTER_REQUEST, function () use ($app) {
                $request = $app->getRequest();
                if ($request->getIsGet() && !$request->getIsAjax() && !$request->getIsActionRequest()
                    && $app->getResponse()->getIsSuccessful()) {
                    $this->get('checkIn')->queueIfDue();
                }
            });
        }
    }

    /**
     * @return string
     */
    public static function dashboardUrl()
    {
        $value = App::env('CRAFT_FLEET_URL');

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return string
     */
    public static function token()
    {
        $value = App::env('CRAFT_FLEET_TOKEN');

        return is_string($value) ? trim($value) : '';
    }

    public function getSettingsResponse(): Response
    {
        return $this->renderSettings();
    }

    public function getReadOnlySettingsResponse(): Response
    {
        return $this->renderSettings();
    }

    private function renderSettings(): Response
    {
        // `{% requireAdmin false %}` is valid only in Craft 5. The controller
        // method accepts the flag on Craft 3.7, 4, and 5, and keeps this page
        // available when allowAdminChanges is disabled.
        Craft::$app->controller->requireAdmin(false);

        return Craft::$app->controller->renderTemplate('craft-fleet/settings', [
            'urlSet' => self::dashboardUrl() !== '',
            'tokenSet' => self::token() !== '',
            'urlAllowed' => CheckIn::isAllowedUrl(self::dashboardUrl()),
            'lastResult' => $this->get('checkIn')->lastResult(),
        ]);
    }
}
