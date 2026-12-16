<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            if (! Schema::hasColumn('document_types', 'signature_required')) {
                $table->boolean('signature_required')
                    ->default(false)
                    ->after('confirmation_attachment_required');
            }

            if (! Schema::hasColumn('document_types', 'approval_required')) {
                $table->boolean('approval_required')
                    ->default(false)
                    ->after('signature_required');
            }

            if (! Schema::hasColumn('document_types', 'required_signers')) {
                $table->json('required_signers')
                    ->nullable()
                    ->after('approval_required');
            }
        });

        // Seed existing types from name heuristics so admin does not start from empty flags.
        // Signing/approval workflow is not enforced here — config only.
        foreach (DB::table('document_types')->select(['id', 'name'])->orderBy('id')->cursor() as $type) {
            [$signatureRequired, $approvalRequired, $signers] = $this->defaultsForName((string) $type->name);

            DB::table('document_types')->where('id', $type->id)->update([
                'signature_required' => $signatureRequired,
                'approval_required' => $approvalRequired,
                'required_signers' => $signers === [] ? null : json_encode(array_values($signers)),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            foreach (['required_signers', 'approval_required', 'signature_required'] as $column) {
                if (Schema::hasColumn('document_types', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * @return array{0: bool, 1: bool, 2: list<string>}
     */
    private function defaultsForName(string $name): array
    {
        $normalized = mb_strtolower(trim($name));

        // Financial / tax packs: accountant signs, manager often visas.
        if ($this->matchesAny($normalized, [
            'pvm deklaracija',
            'gpm313',
            'sam deklaracija',
            'fr0600',
            'darbo užmokesčio priskaitymo',
            'monthly payment report',
            'avansinė apyskaita',
            'dk įrašas',
            'atsiskaitymo lapelis',
            'turnover sheet',
            'balansas',
            'banko išrašas',
        ])) {
            // Signature and approval are mutually exclusive; prefer signature.
            return [true, false, ['accountant', 'manager']];
        }

        // Employment / HR contracts: employee + manager.
        if ($this->matchesAny($normalized, [
            'darbo sutartis',
            'employee contract',
            'employee contract termination',
            'akcijų sertifikatas',
        ])) {
            return [true, false, ['employee', 'manager']];
        }

        // Commercial contracts / NDA: manager (+ accountant for purchase).
        if ($this->matchesAny($normalized, [
            'nuomos sutartis',
            'pirkimo sutartis',
            'pardavimo sutartis',
            'paslaugų sutartis',
            'nda',
            'kita sutartis',
        ])) {
            $signers = str_contains($normalized, 'pirkimo')
                ? ['accountant', 'manager']
                : ['manager'];

            return [true, false, $signers];
        }

        // Orders / shareholder decisions: manager signature.
        if ($this->matchesAny($normalized, [
            'įsakymas',
            'akcininkų sprendimas',
        ])) {
            return [true, false, ['manager']];
        }

        // Employee requests / leave / trip / remote: author + manager.
        if ($this->matchesAny($normalized, [
            'darbuotojo prašymas',
            'atostogų prašymas',
            'prašymas',
            'kasmetinės atostogos',
            'nedarbingumas',
            'neapmokamos atostogos',
            'tėvadienis',
            'mamadienis',
            'komandiruotė',
            'darbas nuotoliu',
        ])) {
            return [true, false, ['employee', 'manager']];
        }

        // Purchase invoices: accountant approval (no signature).
        if ($this->matchesAny($normalized, [
            'pirkimo sąskaita',
            'kreditinė sąskaita',
        ])) {
            return [false, true, ['accountant']];
        }

        if ($this->matchesAny($normalized, [
            'pardavimo sąskaita',
            'proforma',
        ])) {
            return [false, false, []];
        }

        // Safety / other: manager signature by default.
        if ($this->matchesAny($normalized, [
            'priešgaisrinės',
            'kita',
        ])) {
            return [true, false, ['manager']];
        }

        // Unknown types: manager signature so admin starts with usable defaults.
        return [true, false, ['manager']];
    }

    /**
     * @param  list<string>  $needles
     */
    private function matchesAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($haystack === $needle || str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
};
