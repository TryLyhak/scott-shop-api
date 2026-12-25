<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that makes the banner title optional: it only changes the column (no data is
 * dropped) and it can be rolled back. Runs on the test database only (TestCase checks that).
 * MySQL ends the test's transaction on every column change, so the test uses startRaceTest():
 * it commits that transaction on purpose and empties every table after the test.
 */
class BannerTitleMigrationTest extends TestCase
{
    private const MIGRATION = '2026_12_25_161637_make_title_nullable_on_promotional_banners_table.php';

    private function titleIsNullable(): bool
    {
        $column = collect(Schema::getColumns('promotional_banners'))->firstWhere('name', 'title');

        return (bool) $column['nullable'];
    }

    public function test_the_title_becomes_optional_and_the_change_can_be_rolled_back_without_losing_data(): void
    {
        $this->startRaceTest(); // the tables are emptied after this test (see the note above)
        $migration = require database_path('migrations/'.self::MIGRATION);

        // After the migration: a banner may have no title
        $this->assertTrue($this->titleIsNullable());
        $id = DB::table('promotional_banners')->insertGetId([
            'title' => null,
            'image_path' => 'banners/qa/migration-test.jpg',
            'sort_order' => 99,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $withTitle = DB::table('promotional_banners')->insertGetId([
            'title' => 'QA kept title',
            'image_path' => 'banners/qa/migration-test-2.jpg',
            'sort_order' => 100,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            // Rolled back: the title is required again; a banner without one gets "Banner #id", nothing is lost
            $migration->down();
            $this->assertFalse($this->titleIsNullable());
            $this->assertSame("Banner #{$id}", DB::table('promotional_banners')->where('id', $id)->value('title'));
            $this->assertSame('QA kept title', DB::table('promotional_banners')->where('id', $withTitle)->value('title'));

            // And forward again
            $migration->up();
            $this->assertTrue($this->titleIsNullable());
            $this->assertSame('QA kept title', DB::table('promotional_banners')->where('id', $withTitle)->value('title'));
        } finally {
            // Leave the column as the migrations made it (the rows are emptied after the test)
            if (! $this->titleIsNullable()) {
                $migration->up();
            }
        }
    }
}
