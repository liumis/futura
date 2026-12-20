<?php

namespace Tests\Feature;

use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DocumentApproverReassignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentApproverReassignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_liudas_approvals_and_it_company_contact_become_deividas(): void
    {
        $liudas = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'liumis@liumis.com',
        ]);
        $deividas = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'info@futuratextiles.eu',
        ]);
        $kristina = User::factory()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'email' => 'kristina@futuratextiles.eu',
        ]);
        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
            'approval_required' => false,
        ]);

        $fromLiudas = Document::query()->create([
            'document_date' => '2026-12-14',
            'name' => 'Approved by Liudas',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $liudas->getKey(),
            'approval_date' => '2026-12-14 10:00:00',
        ]);
        $fromKristina = Document::query()->create([
            'document_date' => '2026-12-14',
            'name' => 'Approved by Kristina',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $kristina->getKey(),
            'approval_date' => '2026-12-14 10:00:00',
        ]);

        DB::table('document_approvers')->insert([
            [
                'document_id' => $fromLiudas->getKey(),
                'user_id' => $liudas->getKey(),
                'approved_at' => '2026-12-14 10:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'document_id' => $fromKristina->getKey(),
                'user_id' => $liudas->getKey(),
                'approved_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'document_id' => $fromKristina->getKey(),
                'user_id' => $deividas->getKey(),
                'approved_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        CompanySetting::instance()->forceFill([
            'contact_name' => 'Liudas Markevičius',
            'contact_email' => 'liumis@liumis.com',
        ])->save();

        $result = DocumentApproverReassignment::toDeividasArman();

        $this->assertSame(3, $result['approvals']);
        $this->assertTrue($result['company_contact']);
        $this->assertSame($deividas->getKey(), $fromLiudas->fresh()->user_approved_id);
        $this->assertSame($kristina->getKey(), $fromKristina->fresh()->user_approved_id);
        $this->assertSame(
            [$deividas->getKey()],
            DB::table('document_approvers')->where('document_id', $fromLiudas->getKey())->pluck('user_id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$deividas->getKey()],
            DB::table('document_approvers')->where('document_id', $fromKristina->getKey())->pluck('user_id')->all(),
        );

        $company = CompanySetting::instance()->fresh();
        $this->assertSame('Deividas Arman', $company->contact_name);
        $this->assertSame('info@futuratextiles.eu', $company->contact_email);

        $again = DocumentApproverReassignment::toDeividasArman();
        $this->assertSame(0, $again['approvals']);
        $this->assertFalse($again['company_contact']);
    }
}
