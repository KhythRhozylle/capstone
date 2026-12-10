<?php

namespace App\Twig;

use App\Service\DocumentSheetLayout;
use Twig\Attribute\AsTwigFunction;

class DocumentSheetExtension
{
    public function __construct(private readonly DocumentSheetLayout $layout)
    {
    }

    /** @return list<array{key: string, field: ?string, column: ?\App\Entity\OfficeDocumentColumn}> */
    #[AsTwigFunction('document_sheet_layout')]
    public function order(iterable $columns): array
    {
        return $this->layout->order($columns);
    }

    /** @return array<string, string> */
    #[AsTwigFunction('document_sheet_fields')]
    public function fields(): array
    {
        return DocumentSheetLayout::FIELDS;
    }
}
