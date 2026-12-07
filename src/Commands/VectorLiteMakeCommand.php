<?php

namespace ThaKladd\VectorLite\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Contracts\HasVectorType;

use function Laravel\Prompts\select;

class VectorLiteMakeCommand extends Command
{
    public $signature = 'vector-lite:make';

    public $description = 'Create a vector and vector hash column for a model.';

    public function __construct(public Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        // Get a list of all models in the app directory
        $models = $this->files->allFiles(app_path('Models'));
        $modelList = [];
        foreach ($models as $model) {
            $modelName = $model->getFilenameWithoutExtension();
            $modelList[] = $modelName;
        }
        $this->info('This command will create a vector column and a vector hash column for a model.');
        $newValue = select('Select model to add vector columns to:', $modelList);
        $model = 'App\\Models\\'.Str::studly((string) $newValue);

        $this->createMigration($model);
        if (select('Run the migrations?', ['yes', 'no']) === 'yes') {
            $this->call('migrate');
            $this->info('Migrated.');
        } else {
            $this->info("Run 'php artisan migrate' to create the columns.");
        }

        if (select('Make clustering for this vectors?', ['yes', 'no']) === 'yes') {
            /** @var Model $instance */
            $instance = new $model;
            $table = $instance->getTable();
            $this->call('vector-lite:cluster', ['table' => $table]);
        }

        return self::SUCCESS;
    }

    protected function createMigration(string $model): void
    {
        /** @var Model $instance */
        $instance = new $model;
        $table = $instance->getTable();
        $column = $instance instanceof HasVectorType
            ? $instance::vectorColumn()
            : (string) config('vector-lite.vector_column', 'vector');

        $migrationFile = database_path('migrations/'.date('Y_m_d_His').'_alter_'.self::fileName($table).'_add_vector_columns.php');
        $this->files->put($migrationFile, self::migration(
            $table,
            $column,
            $instance->getConnectionName(),
            (bool) config('vector-lite.use_clustering_dimensions', false)
        ));
        $this->info("Created migration: {$migrationFile}");
    }

    /**
     * The migration that adds the vector columns to a table - on the
     * connection of its model, and with the reduced ("_small") columns or
     * without, as it says: its down() drops what its up() added, whatever
     * the config is by then.
     *
     * @internal
     */
    public static function migration(string $table, string $column, ?string $connection, bool $reduced): string
    {
        $stub = <<<'STUB'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        {{schema}}table({{table}}, function (Blueprint $table) {
            $table->vectorLite({{column}}, reduced: {{reduced}});
        });
    }

    public function down()
    {
        {{schema}}table({{table}}, function (Blueprint $table) {
            $table->dropVectorLite({{column}}, reduced: {{reduced}});
        });
    }
};

STUB;

        return strtr($stub, [
            '{{schema}}' => self::schema($connection),
            '{{table}}' => var_export($table, true),
            '{{column}}' => var_export($column, true),
            '{{reduced}}' => $reduced ? 'true' : 'false',
        ]);
    }

    /**
     * "Schema::" - or "Schema::connection('name')->" for a model on another connection.
     *
     * @internal
     */
    public static function schema(?string $connection): string
    {
        return $connection === null ? 'Schema::' : 'Schema::connection('.var_export($connection, true).')->';
    }

    /**
     * A table name as part of a file name.
     *
     * @internal
     */
    public static function fileName(string $table): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]+/', '_', $table);
    }
}
