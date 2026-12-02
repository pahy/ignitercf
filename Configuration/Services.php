<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Dashboard\Widgets\BarChartWidget;
use TYPO3\CMS\Dashboard\Widgets\WidgetInterface;

/**
 * Services that depend on optional packages.
 *
 * EXT:dashboard is only suggested, not required. Registering its classes
 * unconditionally would break the container build of every project that does not install it.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $containerBuilder): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure()->private();

    if (interface_exists(WidgetInterface::class)) {
        $services->load('Pahy\\Ignitercf\\Widgets\\', '../Classes/Widgets/*');

        $widgetBase = [
            'groupNames' => 'systemInfo',
            'iconIdentifier' => 'module-ignitercf',
        ];
        $languageFile = 'LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:';

        $services->set('dashboard.widget.ignitercf.configurationStatus')
            ->class(\Pahy\Ignitercf\Widgets\ConfigurationStatusWidget::class)
            ->tag('dashboard.widget', $widgetBase + [
                'identifier' => 'ignitercf-configuration-status',
                'title' => $languageFile . 'widget.configurationStatus.title',
                'description' => $languageFile . 'widget.configurationStatus.description',
                'height' => 'medium',
                'width' => 'small',
            ]);

        $services->set('dashboard.widget.ignitercf.purgeActivity')
            ->class(BarChartWidget::class)
            ->arg('$dataProvider', new Reference(\Pahy\Ignitercf\Widgets\Provider\PurgeActivityChartDataProvider::class))
            ->tag('dashboard.widget', $widgetBase + [
                'identifier' => 'ignitercf-purge-activity',
                'title' => $languageFile . 'widget.purgeActivity.title',
                'description' => $languageFile . 'widget.purgeActivity.description',
                'height' => 'medium',
                'width' => 'medium',
            ]);
    }
};
