<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MakeModel extends Command
{
    protected $signature = 'make:model-table {tables}';
    protected $description = 'Genera modelos limpios a partir de una o varias tablas separadas por comas';

    public function handle(): int
    {
        $tables = array_filter(array_map('trim', explode(',', $this->argument('tables'))));
        $hasFailure = false;

        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("La tabla '{$table}' no existe.");
                $hasFailure = true;
                continue;
            }

            $columns = Schema::getColumnListing($table);
            $hasTimestamps = in_array('created_at', $columns) && in_array('updated_at', $columns);

            $fillable = array_values(array_diff($columns, ['id']));
            $fillableLines = implode("\n", array_map(fn($col) => "        '{$col}',", $fillable));
            $timestampsLine = $hasTimestamps ? '' : "\n    public \$timestamps = false;\n";

            $className = Str::studly($table);
            $path = app_path("Models/{$className}.php");

            $stub = <<<PHP
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class {$className} extends Model
{
    protected \$table = '{$table}';
{$timestampsLine}
    protected \$fillable = [
{$fillableLines}
    ];
}

PHP;

            File::ensureDirectoryExists(app_path('Models'));
            File::put($path, $stub);

            $this->info("Modelo creado: app/Models/{$className}.php");
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}