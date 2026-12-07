<?php

namespace ThaKladd\VectorLite\Support;

use Illuminate\Database\Eloquent\Model;
use ThaKladd\VectorLite\Collections\VectorModelCollection;
use ThaKladd\VectorLite\Models\VectorModel;

/**
 * @deprecated vector-lite no longer uses this: the clusters of a table are
 *             read through ClusterIndex on every database, and their member
 *             counts are updated in the database right away. Kept for code
 *             that uses it directly.
 */
class ClusterCache
{
    /**
     * @var array<string, self>
     */
    public static array $instances = [];

    /**
     * @var VectorModelCollection<VectorModel>|null
     */
    public ?VectorModelCollection $objects = null;

    /**
     * @var array<int|string, int|string>|null
     */
    public ?array $objectKeys = [];

    public static function getInstance(string $modelClass): self
    {
        return self::$instances[$modelClass] ??= new self($modelClass);
    }

    public static function reset(): void
    {
        self::$instances = [];
    }

    public function __construct(public string $modelClass)
    {
        $this->objects = new VectorModelCollection;
    }

    /**
     * This is called to ensure that the cache contains all the clusters
     */
    public function fetchAllFromDb(): static
    {
        $objects = $this->objects ??= new VectorModelCollection($this->modelClass::all()->keyBy('id')->all());

        $newClusters = $this->modelClass::whereNotIn('id', $objects->keys()->all())->get();
        if ($newClusters->isNotEmpty()) {
            $this->objects = $objects->merge($newClusters->keyBy('id'));
        }

        return $this;
    }

    public function add(VectorModel $modelVector): static
    {
        $this->objects ??= new VectorModelCollection;
        $this->objects[$modelVector->getKey()] = $modelVector;

        return $this;
    }

    public function increment(int $clusterId, string $countColumn, int $count): static
    {
        $this->getOrLoadCluster($clusterId)->$countColumn += $count;

        return $this;
    }

    public function decrement(int $clusterId, string $countColumn, int $count): static
    {
        $this->getOrLoadCluster($clusterId)->$countColumn -= $count;

        return $this;
    }

    private function getOrLoadCluster(int $id): VectorModel
    {
        if (! isset($this->objects[$id])) {
            $model = $this->modelClass::find($id);
            if (! $model) {
                throw new \RuntimeException("Cluster $id not found");
            }
            $this->add($model);
        }

        /** @var VectorModel the add() above put it there */
        return $this->objects?->get($id);
    }

    /**
     * @param  array<int, float|int>|string|VectorModel  $modelVector
     */
    public function findBestByVector(array|string|VectorModel $modelVector): ?Model
    {
        if (! isset($this->objects)) {
            $this->fetchAllFromDb();
        }

        return $this->objects?->findBestByVector($modelVector);
    }

    public function persist(): void
    {
        foreach ($this->objects ?? [] as $object) {
            if ($object->isDirty()) {
                $object->save();
            }
        }
    }
}
