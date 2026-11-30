<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\base;

use Craft;
use craft\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * @since 2.5.2
*/
abstract class BaseSettingsController extends Controller
{
    protected const READ_ONLY_ACTIONS = [];

    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if ($this->isReadOnly() && !in_array($action->id, static::READ_ONLY_ACTIONS, true)) {
            throw new ForbiddenHttpException('Administrative changes are disallowed in this environment.');
        }

        // Require permission
        $this->requirePermission('campaign:settings');

        return parent::beforeAction($action);
    }

    /**
     * @inheritdoc
     */
    public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): Response
    {
        $variables['readOnly'] = $this->isReadOnly();

        return parent::renderTemplate($template, $variables, $templateMode);
    }

    protected function isReadOnly(): bool
    {
        return !Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }
}
