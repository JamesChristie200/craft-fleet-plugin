<?php

namespace statuo\craftfleet\controllers;

use Craft;
use craft\web\Controller;
use statuo\craftfleet\Plugin;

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
        // Sending a report does not change project config, so it stays available
        // when allowAdminChanges is disabled.
        $this->requireAdmin(false);

        $result = Plugin::getInstance()->get('checkIn')->send();
        if (!empty($result['ok'])) {
            Craft::$app->getSession()->setNotice($result['message']);
        } else {
            Craft::$app->getSession()->setError($result['message']);
        }

        return $this->redirectToPostedUrl();
    }
}
