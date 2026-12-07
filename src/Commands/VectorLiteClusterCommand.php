<?php

namespace ThaKladd\VectorLite\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Commands\Concerns\ReadsArguments;
use ThaKladd\VectorLite\VectorLite;

use function Laravel\Prompts\select;

class VectorLiteClusterCommand extends Command
{
    use ReadsArguments;

    public $signature = 'vector-lite:cluster {table : The name of the base table}';

    public $description = 'Create a cluster for a vector column in a table';

    public function __construct(public Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $timestamp = date('Y_m_d_His');
        $forTableName = $this->stringArgument('table');
        $modelClass = 'App\\Models\\'.Str::singular(Str::studly($forTableName));
        $clusterModelClass = $modelClass.'Cluster';
        $clusterModelTable = Str::singular(Str::snake($forTableName)).'_clusters';

        // On the connection of the model, when there is one.
        $connection = class_exists($modelClass) && is_a($modelClass, Model::class, true)
            ? (new $modelClass)->getConnectionName()
            : null;

        $this->info('This will create a new table and model for the cluster.');
        $this->createMigration($forTableName, $clusterModelTable, $timestamp, $connection);
        $this->createModel($clusterModelClass);

        if (select('Run the migrations?', ['yes', 'no']) === 'yes') {
            $this->call('migrate');
            $this->info('Cluster table migrated.');
        } else {
            $this->info("Run 'php artisan migrate' to create the cluster table.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  int|string  $timestamp
     */
    protected function createMigration(string $modelTable, string $newTable, $timestamp, ?string $connection = null): void
    {
        $migrationFile = database_path("migrations/{$timestamp}_create_".VectorLiteMakeCommand::fileName($newTable).'_table.php');
        $this->files->put($migrationFile, self::migration(
            $modelTable,
            $newTable,
            $connection,
            (string) config('vector-lite.vector_column', 'vector'),
            (bool) config('vector-lite.use_clustering_dimensions', false)
        ));
        $this->info("Created migration: {$migrationFile}");
    }

    /**
     * The migration that creates the cluster table of a model's table and
     * adds the cluster columns to the model's table - on the connection of
     * the model, with the reduced ("_small") columns or without, as it says.
     *
     * @internal
     */
    public static function migration(string $modelTable, string $clusterTable, ?string $connection, string $column, bool $reduced): string
    {
        $foreignColumn = Str::singular($clusterTable);

        $stub = <<<'STUB'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        {{schema}}create({{clusterTable}}, function (Blueprint $table) {
            $table->id();
            $table->vectorLiteCluster({{column}}, reduced: {{reduced}});
            $table->integer({{countColumn}})->default(0);
            $table->timestamps();
        });

        {{schema}}table({{modelTable}}, function (Blueprint $table) {
            // The index is what lets a search read only the rows of the
            // clusters it picked - SQLite does not index a foreign key itself.
            $table->foreignId({{foreignKey}})->nullable()->index()->constrained({{clusterTable}});
            $table->double({{matchColumn}})->nullable()->after({{foreignKey}});
        });

        // One row per cluster table, counted up whenever its clusters change:
        // how every process knows that its copy of them is current. Shared by
        // the clustered models of the database, so down() leaves it.
        if (! {{schema}}hasTable({{versionsTable}})) {
            {{schema}}create({{versionsTable}}, function (Blueprint $table) {
                $table->string('cluster_table')->primary();
                $table->unsignedBigInteger('version')->default(0);
            });
        }
    }

    public function down()
    {
        // The foreign key first: a table something still refers to can't be
        // dropped.
        {{schema}}table({{modelTable}}, function (Blueprint $table) {
            if ($this->hasForeignKeys()) {
                $table->dropForeign([{{foreignKey}}]);
            }
            $table->dropIndex([{{foreignKey}}]);
            $table->dropColumn({{foreignKey}});
            $table->dropColumn({{matchColumn}});
        });
        {{schema}}dropIfExists({{clusterTable}});
    }

    /**
     * Laravel 10 and the first releases of 11 neither add a foreign key to a
     * table that exists on SQLite nor drop one there: up() made none then.
     */
    private function hasForeignKeys(): bool
    {
        if ({{schema}}getConnection()->getDriverName() !== 'sqlite') {
            return true;
        }

        $grammar = \Illuminate\Database\Schema\Grammars\SQLiteGrammar::class;

        return method_exists($grammar, 'compileDropForeign')
            && (new \ReflectionMethod($grammar, 'compileDropForeign'))->getDeclaringClass()->getName() === $grammar;
    }
};

STUB;

        return strtr($stub, [
            '{{schema}}' => VectorLiteMakeCommand::schema($connection),
            '{{clusterTable}}' => var_export($clusterTable, true),
            '{{modelTable}}' => var_export($modelTable, true),
            '{{column}}' => var_export($column, true),
            '{{reduced}}' => $reduced ? 'true' : 'false',
            '{{countColumn}}' => var_export(Str::singular($modelTable).'_count', true),
            '{{foreignKey}}' => var_export($foreignColumn.'_id', true),
            '{{matchColumn}}' => var_export($foreignColumn.'_match', true),
            '{{versionsTable}}' => var_export(VectorLite::CLUSTER_VERSIONS_TABLE, true),
        ]);
    }

    protected function createModel(string $className): void
    {
        // Call an artisan command to create a model
        $this->call('vector-lite:make:cluster', ['name' => $className]);
        $this->info("Created model: {$className}");
    }
}
