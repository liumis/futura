<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('documents', 'approving_person_ids')) {
                $table->json('approving_person_ids')->nullable()->after('approving_persons');
            }
        });

        if (! Schema::hasColumn('documents', 'approving_person_ids') || ! Schema::hasTable('users')) {
            return;
        }

        $users = User::query()->get(['id', 'name', 'surname', 'email']);
        $byName = [];

        foreach ($users as $user) {
            $label = trim(($user->name ?? '').' '.($user->surname ?? ''));
            if ($label === '') {
                $label = trim((string) $user->email);
            }
            if ($label !== '') {
                $byName[mb_strtolower($label)] = (int) $user->id;
            }
        }

        DB::table('documents')
            ->whereNotNull('approving_persons')
            ->where('approving_persons', '!=', '')
            ->orderBy('id')
            ->each(function (object $document) use ($byName): void {
                $ids = [];

                foreach (preg_split('/\s*,\s*/', (string) $document->approving_persons) ?: [] as $name) {
                    $key = mb_strtolower(trim($name));
                    if ($key !== '' && isset($byName[$key])) {
                        $ids[] = $byName[$key];
                    }
                }

                $ids = array_values(array_unique($ids));

                if ($ids === []) {
                    return;
                }

                DB::table('documents')->where('id', $document->id)->update([
                    'approving_person_ids' => json_encode($ids),
                ]);
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('documents') || ! Schema::hasColumn('documents', 'approving_person_ids')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropColumn('approving_person_ids');
        });
    }
};
