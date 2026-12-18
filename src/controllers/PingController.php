<?php

namespace statuo\craftfleet\controllers;

use Craft;
use craft\web\Controller;
use statuo\craftfleet\Plugin;
use yii\web\Response;

class PingController extends Controller
{
    /**
     * Anonymous POST used by the dashboard. Normal pages never reach this action.
     */
    public function init(): void
    {
        parent::init();
        $this->allowAnonymous = self::ALLOW_ANONYMOUS_LIVE | self::ALLOW_ANONYMOUS_OFFLINE;
    }

    /**
     * @param \yii\base\Action $action
     * @return bool
     */
    public function beforeAction($action): bool
    {
        // The dashboard has no control-panel session or CSRF cookie.
        $this->enableCsrfValidation = false;

        return parent::beforeAction($action);
    }

    /**
     * @return Response
     */
    public function actionIndex()
    {
        $accepted = false;
        if (Craft::$app->getRequest()->getIsPost()) {
            $accepted = Plugin::getInstance()->get('checkIn')->acceptPing($this->presentedHash());
        }

        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->data = '';
        $response->setStatusCode($accepted ? 204 : 404);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * @return string|null
     */
    private function presentedHash()
    {
        $values = Craft::$app->getRequest()->getHeaders()->get('X-Craft-Fleet-Hash', [], false);
        if (!is_array($values) || count($values) !== 1 || !is_string($values[0])) {
            return null;
        }

        return $values[0];
    }
}
