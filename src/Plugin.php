<?php

namespace payload\craftfleet;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\helpers\App;
use craft\web\ErrorHandler;
use payload\craftfleet\services\CheckIn;
use payload\craftfleet\services\Health;
use payload\craftfleet\services\PageTiming;
use payload\craftfleet\services\ReportBuilder;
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
        return $this->renderSettings(false);
    }

    public function getReadOnlySettingsResponse(): Response
    {
        return $this->renderSettings(true);
    }

    private function renderSettings(bool $readOnly): Response
    {
        // Craft's default settings wrapper already contains a save form and namespaces its inputs.
        return Craft::$app->controller->renderTemplate('craft-fleet/settings', [
            'readOnly' => $readOnly,
            'urlSet' => self::dashboardUrl() !== '',
            'tokenSet' => self::token() !== '',
            'urlAllowed' => CheckIn::isAllowedUrl(self::dashboardUrl()),
            'lastResult' => $this->get('checkIn')->lastResult(),
        ]);
    }
}
