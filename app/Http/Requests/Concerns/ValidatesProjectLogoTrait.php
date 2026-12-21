<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Rules\BrandingImageRule;
use App\Rules\ScannedUploadRule;
use Illuminate\Http\UploadedFile;

/**
 * The optional project logo of the project form (#287): raster images up to 256 KB.
 */
trait ValidatesProjectLogoTrait
{
    public const int LOGO_MAX_KILOBYTES = 256;

    /**
     * @return array<string, list<mixed>>
     */
    protected function projectLogoRules(): array
    {
        return [
            'logo' => [
                'bail',
                'nullable',
                'file',
                'max:'.self::LOGO_MAX_KILOBYTES,
                new BrandingImageRule,
                new ScannedUploadRule,
            ],
        ];
    }

    /** The uploaded logo, when the form sent one. */
    public function logoUpload(): ?UploadedFile
    {
        $upload = $this->file('logo');

        return $upload instanceof UploadedFile ? $upload : null;
    }
}
