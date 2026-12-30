<?php

declare(strict_types=1);

namespace Netgen\IbexaFieldTypeEnhancedLinkBundle\DependencyInjection;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;
use Symfony\Component\Yaml\Yaml;

use function class_exists;
use function file_get_contents;

class NetgenIbexaFieldTypeEnhancedLinkExtension extends Extension implements PrependExtensionInterface
{
    /**
     * @throws \Exception
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__ . '/../Resources/config'),
        );

        $loader->load('services.yaml');

        // An earlier core has no storage on MongoDB
        if (class_exists(Storage::class)) {
            $loader->load('mongodb.yaml');
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependKernelSettings($container);
    }

    public function prependKernelSettings(ContainerBuilder $container): void
    {
        $configFile = __DIR__ . '/../Resources/config/kernel.yaml';
        $config = Yaml::parse(file_get_contents($configFile));
        $container->prependExtensionConfig('ibexa', $config);
        $container->addResource(new FileResource($configFile));
    }
}
