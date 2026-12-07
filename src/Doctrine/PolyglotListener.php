<?php

/*
 * (c) webfactory GmbH <info@webfactory.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Webfactory\Bundle\PolyglotBundle\Doctrine;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use WeakMap;
use Webfactory\Bundle\PolyglotBundle\Locale\DefaultLocaleProvider;

final class PolyglotListener
{
    private const CACHE_SALT = '$WebfactoryPolyglot';

    /**
     * Field to cache TranslatableClassMetadata information for a class and all of its
     * parent classes, indexed by the leaf (child) class.
     *
     * @var array<class-string, list<TranslatableClassMetadata>>
     */
    private array $translatableClassMetadatasByClass = [];

    /**
     * Field to cache TranslatableClassMetadata information by class name.
     *
     * @var array<class-string, ?TranslatableClassMetadata>
     */
    private array $translatedClasses = [];

    /**
     * @var WeakMap<object, true>
     */
    private WeakMap $entitiesWithTranslatables;

    /**
     * @var list<PersistentTranslatable>
     */
    private array $ejectedTranslatables = [];

    public function __construct(
        private readonly DefaultLocaleProvider $defaultLocaleProvider,
        private readonly LoggerInterface $logger = null ?? new NullLogger(),
        private readonly RuntimeReflectionService $reflectionService = new RuntimeReflectionService(),
    ) {
        $this->entitiesWithTranslatables = new WeakMap();
    }

    public function onClear(OnClearEventArgs $args): void
    {
        $this->entitiesWithTranslatables = new WeakMap();
    }

    public function postLoad(LifecycleEventArgs $event): void
    {
        // Called when the entity has been hydrated
        $this->injectPersistentTranslatables($event->getObjectManager(), $event->getObject());
    }

    public function prePersist(LifecycleEventArgs $event): void
    {
        // Called when a new entity is passed to persist() for the first time
        $this->injectPersistentTranslatables($event->getObjectManager(), $event->getObject());
    }

    private function injectPersistentTranslatables(EntityManager $entityManager, object $object): void
    {
        $hasTranslatables = false;

        foreach ($this->getTranslationMetadatas($object, $entityManager) as $tm) {
            $tm->injectNewPersistentTranslatables($object, $entityManager, $this->defaultLocaleProvider);
            $hasTranslatables = true;
        }

        if ($hasTranslatables) {
            $this->entitiesWithTranslatables[$object] = true;
        }
    }

    public function preFlush(PreFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();

        foreach ($this->entitiesWithTranslatables as $object => $ignored) {
            foreach ($this->getTranslationMetadatas($object, $em) as $tm) {
                $this->ejectedTranslatables = array_merge($this->ejectedTranslatables, $tm->ejectPersistentTranslatables($object));
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        foreach ($this->ejectedTranslatables as $persistentTranslatable) {
            $persistentTranslatable->inject();
        }
        $this->ejectedTranslatables = [];
    }

    /**
     * @return list<TranslatableClassMetadata>
     */
    private function getTranslationMetadatas(object $entity, EntityManager $em): array
    {
        $class = $entity::class;

        if (!isset($this->translatableClassMetadatasByClass[$class])) {
            $this->translatableClassMetadatasByClass[$class] = [];
            $classMetadata = $em->getClassMetadata($class);

            foreach (array_merge([$classMetadata->name], $classMetadata->parentClasses) as $className) {
                if ($tm = $this->loadTranslationMetadataForClass($className, $em)) {
                    $this->translatableClassMetadatasByClass[$class][] = $tm;
                }
            }
        }

        return $this->translatableClassMetadatasByClass[$class];
    }

    private function loadTranslationMetadataForClass($className, EntityManager $em): ?TranslatableClassMetadata
    {
        // In memory cache
        if (isset($this->translatedClasses[$className])) {
            return $this->translatedClasses[$className];
        }

        $metadataFactory = $em->getMetadataFactory();
        $cache = $em->getConfiguration()->getMetadataCache();
        $item = $cache?->getItem($this->getCacheKey($className));

        // Check isHit() instead of hasItem(): An entry the cache cannot read (e.g. one written by an incompatible
        // version of symfony/var-exporter) may exist, but its value would read as null here.
        if ($item?->isHit()) {
            $data = $item->get();
            if (null === $data) {
                $this->translatedClasses[$className] = null;

                return null;
            }

            $wakeup = TranslatableClassMetadata::wakeup($data, $this->reflectionService);
            $wakeup->setLogger($this->logger);
            $this->translatedClasses[$className] = $wakeup;

            return $wakeup;
        }

        // Load/parse
        $meta = TranslatableClassMetadata::parseFromClass($className, $metadataFactory);

        if (null !== $meta) {
            $meta->setLogger($this->logger);
            $this->translatedClasses[$className] = $meta;
        }

        // Save if cache driver available
        if ($cache) {
            $item->set($meta?->sleep());
            $cache->save($item);
        }

        return $meta;
    }

    // this is taken from \Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory::escapeClassName
    private function getCacheKey(string $class): string
    {
        if (str_contains($class, '@')) {
            // anonymous class: replace all PSR6-reserved characters
            return str_replace(["\0", '\\', '/', '@', ':', '{', '}', '(', ')'], '.', $class).self::CACHE_SALT;
        }

        return str_replace('\\', '.', $class).self::CACHE_SALT;
    }
}
