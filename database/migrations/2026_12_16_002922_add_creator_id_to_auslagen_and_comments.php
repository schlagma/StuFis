<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses and comments reference their creator by user id. The username in `auslagen.created`
 * ("date;username;name") and `comments.creator` is only kept for display, it is not unique across
 * realms. NULL: the creator has no account (anymore).
 */
return new class extends Migration
{
    private const array TABLES = ['auslagen' => 'created', 'comments' => 'creator'];

    public function up(): void
    {
        // matched in PHP: exact like the former ownership check, and upgraded instances may mix
        // collations between these tables
        $userIds = DB::table('user')->oldest('updated_at')->orderBy('id')->get(['id', 'username'])
            // if a username exists more than once, the most recently used account wins
            ->mapWithKeys(static fn (object $user): array => ["name:$user->username" => $user->id]);

        foreach (self::TABLES as $tableName => $nameColumn) {
            // guarded because MariaDB cannot roll back DDL, a failed run has to be repeatable
            if (! Schema::hasColumn($tableName, 'creator_id')) {
                Schema::table($tableName, static function (Blueprint $table) use ($nameColumn): void {
                    // signed int like user.id
                    $table->integer('creator_id')->nullable()->after($nameColumn);
                    $table->foreign('creator_id')->references('id')->on('user')->nullOnDelete();
                });
            }

            DB::table($tableName)->whereNull('creator_id')->distinct()->pluck($nameColumn)
                ->groupBy(static fn (string $value): string => 'name:'.($tableName === 'auslagen' ? explode(';', $value)[1] ?? '' : $value))
                ->each(static function (Collection $values, string $key) use ($userIds, $tableName, $nameColumn): void {
                    if (! $userIds->has($key)) {
                        return;
                    }
                    foreach ($values->chunk(500) as $chunk) {
                        DB::table($tableName)->whereNull('creator_id')->whereIn($nameColumn, $chunk->all())
                            ->update(['creator_id' => $userIds[$key]]);
                    }
                });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $tableName) {
            Schema::table($tableName, static function (Blueprint $table): void {
                $table->dropForeign(['creator_id']);
                $table->dropColumn('creator_id');
            });
        }
    }
};
