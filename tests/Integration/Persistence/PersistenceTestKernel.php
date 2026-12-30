<?php

declare(strict_types=1);

namespace Nowo\RuntimeEnvBundle\Tests\Integration\Persistence;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\DoctrineEncryptBundle\NowoDoctrineEncryptBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\RuntimeEnvBundle\NowoRuntimeEnvBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function getmypid;
use function md5;
use function serialize;
use function sys_get_temp_dir;

/**
 * Host kernel of the rule 6 tests (1.5): real DoctrineBundle on SQLite files, configurable managers and
 * `nowo_runtime_env.database`, two host routes (`/t/set/{name}`, `/t/fail`).
 */
final class PersistenceTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $doctrine host `doctrine` config
     * @param array<string, mixed> $database `nowo_runtime_env.database`
     * @param bool $encrypted registers DoctrineEncryptBundle (Halite, a key of its own in the cache directory)
     */
    public function __construct(
        private readonly array $doctrine,
        private readonly array $database = [],
        private readonly bool $encrypted = false,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new NowoFormKitBundle();
        if ($this->encrypted) {
            yield new NowoDoctrineEncryptBundle();
        }
        yield new NowoRuntimeEnvBundle();
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir() . '/nowo-runtime-env-persistence';
    }

    public function getCacheDir(): string
    {
        // The process id keeps a container compiled by an earlier run (e.g. `composer test` before the coverage run) from
        // being reused: a cached container skips the extension's prepend() and would hide it from the coverage report.
        return $this->getProjectDir() . '/' . md5(serialize([$this->doctrine, $this->database, $this->encrypted])) . '-' . getmypid() . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'persistence-test-secret',
            'test'                 => true,
            'http_method_override' => false,
            'router'               => ['utf8' => true],
            'csrf_protection'      => true,
            'form'                 => ['csrf_protection' => true],
            'session'              => ['storage_factory_id' => 'session.storage.factory.mock_file'],
        ]);
        $container->extension('doctrine', $this->doctrine);
        if ($this->encrypted) {
            $container->extension('nowo_doctrine_encrypt', [
                'default_config' => 'runtime_env',
                'configs'        => ['runtime_env' => ['encryptor_class' => 'Halite', 'secret_directory_path' => '%kernel.cache_dir%']],
            ]);
        }
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(PersistenceTestController::class)
            ->autowire()
            ->public()
            ->tag('controller.service_arguments');
        $container->extension('nowo_runtime_env', [
            'web_ui'   => ['enabled' => false],
            'security' => ['allow_unauthenticated' => true],
            'database' => $this->database,
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('t_set', '/t/set/{name}')->controller([PersistenceTestController::class, 'set']);
        $routes->add('t_fail', '/t/fail')->controller([PersistenceTestController::class, 'fail']);
    }
}
