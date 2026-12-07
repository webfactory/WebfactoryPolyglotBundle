<?php

namespace Webfactory\Bundle\PolyglotBundle\Tests\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Webfactory\Bundle\PolyglotBundle\Doctrine\PolyglotListener;
use Webfactory\Bundle\PolyglotBundle\Locale\DefaultLocaleProvider;
use Webfactory\Bundle\PolyglotBundle\Tests\Fixtures\Entity\TestEntity;
use Webfactory\Bundle\PolyglotBundle\TranslatableInterface;

class PolyglotListenerTest extends KernelTestCase
{
    /**
     * @test
     */
    public function treats_cache_entries_that_cannot_be_read_as_cache_misses(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $entityManager->getConfiguration()->setMetadataCache(new UnreadableEntriesCachePool());
        $listener = new PolyglotListener(new DefaultLocaleProvider());
        $entity = new TestEntity('text');

        $listener->postLoad(new LifecycleEventArgs($entity, $entityManager));

        self::assertInstanceOf(TranslatableInterface::class, $entity->getText());
    }
}

/**
 * Simulates a cache whose entries exist but cannot be read, e.g. entries written by an incompatible version of the
 * code that serialized them: hasItem() reports them, but getItem() returns a cache miss.
 */
final class UnreadableEntriesCachePool implements CacheItemPoolInterface
{
    private ArrayAdapter $emptyPool;

    public function __construct()
    {
        $this->emptyPool = new ArrayAdapter();
    }

    public function getItem(string $key): CacheItemInterface
    {
        return $this->emptyPool->getItem($key);
    }

    public function getItems(array $keys = []): iterable
    {
        return $this->emptyPool->getItems($keys);
    }

    public function hasItem(string $key): bool
    {
        return true;
    }

    public function clear(): bool
    {
        return true;
    }

    public function deleteItem(string $key): bool
    {
        return true;
    }

    public function deleteItems(array $keys): bool
    {
        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }
}
