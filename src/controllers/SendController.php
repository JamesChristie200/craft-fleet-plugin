<?php

namespace payload\craftfleet\controllers;

use Craft;
use craft\web\Controller;
use payload\craftfleet\Plugin;

class SendController extends Controller
{
    /**
     * Authenticated control-panel action. Anonymous access stays off.
     *
     * @return \yii\web\Response
     */
    public function actionIndex()
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAdmin();

        $result = Plugin::getInstance()->get('checkIn')->send();
        if (!empty($result['ok'])) {
            Craft::$app->getSession()->setNotice($result['message']);
        } else {
            Craft::$app->getSession()->setError($result['message']);
        }

        return $this->redirectToPostedUrl();
    }
}
