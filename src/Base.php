<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * Common utilities and building blocks for LindemannRock Craft CMS plugins
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\base;

use Craft;
use craft\console\Application as ConsoleApplication;
use craft\events\RegisterTemplateRootsEvent;
use craft\web\View;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\base\queue\ReservationAwareJobInterface;
use lindemannrock\base\twigextensions\ColorExtension;
use lindemannrock\base\twigextensions\DateTimeExtension;
use lindemannrock\base\twigextensions\ExportExtension;
use lindemannrock\base\twigextensions\GeoExtension;
use lindemannrock\base\twigextensions\LabelExtension;
use lindemannrock\base\twigextensions\PluginExtension;
use lindemannrock\base\twigextensions\PluginThemeStyleExtension;
use yii\base\Event;
use yii\base\Module;
use yii\queue\ExecEvent;
use yii\queue\Queue;

/**
 * Base Module
 *
 * Provides common utilities for LindemannRock plugins:
 * - Settings traits (displayName, persistence, config)
 * - Plugin helpers (bootstrap, config override)
 * - DateTime helper (centralized date/time formatting)
 * - Twig extensions (plugin name helpers, datetime filters)
 * - Shared templates (plugin-credit, etc.)
 *
 * @author LindemannRock
 * @since 5.0.0
 */
class Base extends Module
{
    /**
     * @var bool Whether the module has been registered
     */
    private static bool $registered = false;

    /**
     * Register the base module with Craft
     *
     * This method is idempotent - calling it multiple times has no effect.
     * Should be called by consuming plugins in their init() method via PluginHelper::bootstrap()
     */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        $moduleId = 'lindemannrock-base';

        if (!Craft::$app->hasModule($moduleId)) {
            Craft::$app->setModule($moduleId, [
                'class' => self::class,
            ]);

            // Initialize the module
            Craft::$app->getModule($moduleId);
        }

        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, static function(ExecEvent $event): void {
            if ($event->error !== null || !$event->job instanceof ReservationAwareJobInterface) {
                return;
            }

            try {
                $event->job->beforeExecuteAttempt($event->attempt);
            } catch (\Throwable $error) {
                // Yii dispatches beforeExec outside its execute() try/catch.
                // Setting error routes the rejection through the job's normal retry policy.
                $event->error = $error;
            }
        });

        // Register template root for shared templates
        Event::on(
            View::class,
            View::EVENT_REGISTER_CP_TEMPLATE_ROOTS,
            function(RegisterTemplateRootsEvent $event) {
                $event->roots['lindemannrock-base'] = __DIR__ . '/templates';
            }
        );

        // Register base translation category for shared UI copy.
        PluginHelper::registerTranslations('lindemannrock-base', __DIR__ . '/translations');

        // Register Twig extensions
        // Note: registerTwigExtension() queues extensions - no need to check if Twig exists
        Craft::$app->getView()->registerTwigExtension(new DateTimeExtension());
        Craft::$app->getView()->registerTwigExtension(new ColorExtension());
        Craft::$app->getView()->registerTwigExtension(new ExportExtension());
        Craft::$app->getView()->registerTwigExtension(new GeoExtension());
        Craft::$app->getView()->registerTwigExtension(new LabelExtension());
        Craft::$app->getView()->registerTwigExtension(new PluginExtension());
        Craft::$app->getView()->registerTwigExtension(new PluginThemeStyleExtension());

        self::$registered = true;
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        if (Craft::$app instanceof ConsoleApplication) {
            $this->controllerNamespace = 'lindemannrock\base\console\controllers';
        }

        parent::init();

        // Set alias for the base module
        Craft::setAlias('@lindemannrock/base', __DIR__);
    }
}
