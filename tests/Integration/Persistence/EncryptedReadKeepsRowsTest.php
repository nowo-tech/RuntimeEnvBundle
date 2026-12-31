<?php

declare(strict_types=1);

namespace Nowo\RuntimeEnvBundle\Tests\Integration\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\RuntimeEnvBundle\Concurrency\RuntimeEnvRowVersions;
use Nowo\RuntimeEnvBundle\Entity\RuntimeEnvVariable;
use Nowo\RuntimeEnvBundle\Service\RuntimeEnvReaderInterface;
use Nowo\RuntimeEnvBundle\Service\RuntimeEnvWriterInterface;
use Nowo\RuntimeEnvBundle\Tests\Fixtures\Host\HostNote;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use ParagonIE\Halite\KeyFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

use function dirname;

/**
 * Reading variables with the real DoctrineEncryptBundle never writes them: the bundle decrypts a loaded value through
 * the entity's setter, which is not a change of the row. Only the writer's changes update `updated_at` and advance the
 * row version.
 */
final class EncryptedReadKeepsRowsTest extends TestCase
{
    /** Older than any flush of the test: `updated_at` has a precision of one second. */
    private const STORED_UPDATED_AT = '2020-01-01 00:00:00';

    private ?PersistenceTestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    public function testAHostFlushAfterReadingTheVariablesDoesNotWriteThem(): void
    {
        $container = $this->boot();
        $manager   = $this->manager($container);
        $before    = $this->rows($manager);
        self::assertStringEndsWith('<ENC>', (string) $before['API_TOKEN']['value']);

        $reader = $container->get(RuntimeEnvReaderInterface::class);
        self::assertInstanceOf(RuntimeEnvReaderInterface::class, $reader);
        self::assertSame('value-one', $reader->get('API_TOKEN'));

        $manager->persist(new HostNote('host change'));
        $manager->flush();
        $manager->flush();

        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM host_note'));
        self::assertSame($before, $this->rows($manager));
    }

    public function testAnOpenEditPageStaysValidWhenAnotherRequestOnlyReadsTheVariables(): void
    {
        $container = $this->boot();
        $manager   = $this->manager($container);
        $versions  = new RuntimeEnvRowVersions($this->registry($container), 'default', 'runtime_env_variables');
        $id        = (int) $this->rows($manager)['API_TOKEN']['id'];
        $page      = (int) $versions->current($id);

        $reader = $container->get(RuntimeEnvReaderInterface::class);
        self::assertInstanceOf(RuntimeEnvReaderInterface::class, $reader);
        self::assertSame('value-two', $reader->get('OTHER_TOKEN'));
        $manager->persist(new HostNote('host change'));
        $manager->flush();

        $versions->saveEdit($id, $page, function () use ($container): void {
            $this->writer($container)->updateByName('API_TOKEN', 'edited', null, true);
        });
        self::assertSame('edited', $this->reload($manager, 'API_TOKEN')->getValue());
    }

    /**
     * The runner refuses a host manager with pending changes: a read must not count as one.
     */
    public function testAHostTransactionRunnerAcceptsTheManagerAfterARead(): void
    {
        $container = $this->boot();
        $manager   = $this->manager($container);
        $manager->getRepository(RuntimeEnvVariable::class)->findAll();

        $result = DoctrineTransactionRunner::forHostEntityManager($manager, $this->registry($container))->run(static fn (): string => 'ran');

        self::assertSame('ran', $result);
    }

    public function testAWriteStampsOnlyTheWrittenRow(): void
    {
        $container = $this->boot();
        $manager   = $this->manager($container);
        $before    = $this->rows($manager);
        $manager->getRepository(RuntimeEnvVariable::class)->findAll();

        $this->writer($container)->updateByName('API_TOKEN', 'rotated', null, true);

        $after = $this->rows($manager);
        self::assertSame($before['OTHER_TOKEN'], $after['OTHER_TOKEN']);
        self::assertStringEndsWith('<ENC>', (string) $after['API_TOKEN']['value']);
        self::assertNotSame($before['API_TOKEN']['value'], $after['API_TOKEN']['value']);
        self::assertNotSame(self::STORED_UPDATED_AT, $after['API_TOKEN']['updated_at']);
        self::assertSame((int) $before['API_TOKEN']['row_version'] + 1, (int) $after['API_TOKEN']['row_version']);
        self::assertSame('rotated', $this->reload($manager, 'API_TOKEN')->getValue());
    }

    /**
     * Host code that sets a value on the entity without touch(): saved, and open edit pages become stale, but
     * `updated_at` keeps its time (UPGRADING).
     */
    public function testAValueSetWithoutTouchIsSavedAndKeepsTheTimestamp(): void
    {
        $container = $this->boot();
        $manager   = $this->manager($container);
        $before    = $this->rows($manager);

        $this->reload($manager, 'API_TOKEN')->setValue('set-by-the-host');
        $manager->flush();

        $after = $this->rows($manager);
        self::assertSame($before['OTHER_TOKEN'], $after['OTHER_TOKEN']);
        self::assertStringEndsWith('<ENC>', (string) $after['API_TOKEN']['value']);
        self::assertSame((int) $before['API_TOKEN']['row_version'] + 1, (int) $after['API_TOKEN']['row_version']);
        self::assertSame(self::STORED_UPDATED_AT, $after['API_TOKEN']['updated_at']);
        self::assertSame('set-by-the-host', $this->reload($manager, 'API_TOKEN')->getValue());
    }

    /**
     * Two encrypted variables stored by an earlier request, `updated_at` in the past.
     */
    private function boot(): ContainerInterface
    {
        $this->kernel = new PersistenceTestKernel([
            'dbal' => ['url' => 'sqlite:///%kernel.cache_dir%/encrypted.sqlite'],
            'orm'  => ['mappings' => ['Host' => [
                'type'      => 'attribute',
                'dir'       => dirname(__DIR__, 2) . '/Fixtures/Host',
                'prefix'    => 'Nowo\\RuntimeEnvBundle\\Tests\\Fixtures\\Host',
                'is_bundle' => false,
            ]]],
        ], encrypted: true);
        $this->kernel->boot();
        // DoctrineEncrypt never creates a missing key by itself: a throwaway one for this run.
        KeyFactory::save(KeyFactory::generateEncryptionKey(), $this->kernel->getCacheDir() . '/.Halite.runtime_env.key');
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        $manager = $this->manager($container);
        $tool    = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());

        $this->writer($container)->createVariable('API_TOKEN', 'value-one');
        $this->writer($container)->createVariable('OTHER_TOKEN', 'value-two');
        $manager->clear();
        $manager->getConnection()->executeStatement('UPDATE runtime_env_variables SET updated_at = ?', [self::STORED_UPDATED_AT]);

        return $container;
    }

    /**
     * @return array<string, array<string, mixed>> the stored rows by name, as the database holds them
     */
    private function rows(EntityManagerInterface $manager): array
    {
        $rows = [];
        foreach ($manager->getConnection()->fetchAllAssociative('SELECT * FROM runtime_env_variables ORDER BY id') as $row) {
            self::assertIsString($row['name']);
            $rows[$row['name']] = $row;
        }

        return $rows;
    }

    private function reload(EntityManagerInterface $manager, string $name): RuntimeEnvVariable
    {
        $manager->clear();
        $variable = $manager->getRepository(RuntimeEnvVariable::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(RuntimeEnvVariable::class, $variable);

        return $variable;
    }

    private function writer(ContainerInterface $container): RuntimeEnvWriterInterface
    {
        $writer = $container->get(RuntimeEnvWriterInterface::class);
        self::assertInstanceOf(RuntimeEnvWriterInterface::class, $writer);

        return $writer;
    }

    private function manager(ContainerInterface $container): EntityManagerInterface
    {
        $manager = $this->registry($container)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function registry(ContainerInterface $container): ManagerRegistry
    {
        $registry = $container->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }
}
