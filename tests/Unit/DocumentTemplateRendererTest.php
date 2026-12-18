<?php

namespace Tests\Unit;

use App\Services\DocumentTemplateRenderer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DocumentTemplateRendererTest extends TestCase
{
    #[Test]
    public function it_replaces_placeholders(): void
    {
        $out = DocumentTemplateRenderer::render(
            'Hello {{employee}} from {{from}} to {{to}}.',
            [
                'employee' => 'Žaneta',
                'from' => '2026-12-28',
                'to' => '2026-12-29',
            ],
        );

        $this->assertSame('Hello Žaneta from 2026-12-28 to 2026-12-29.', $out);
    }
}
