<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class MarketplaceImageStorage
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/marketplace-images')] private readonly string $directory,
        private readonly ValidatorInterface $validator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function imageConstraint(): Image
    {
        return new Image(maxSize: '5M', mimeTypes: ['image/jpeg', 'image/png', 'image/webp'], maxWidth: 6000, maxHeight: 6000, maxPixels: 36000000);
    }

    public function store(UploadedFile $image): string
    {
        if (count($this->validator->validate($image, self::imageConstraint())) > 0) {
            throw new FileException('Select a valid JPEG, PNG or WebP image up to 5 MB and 6000 × 6000 pixels.');
        }
        $extension = match ($image->getMimeType()) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw new FileException('Unsupported marketplace image type.'),
        };
        $filename = bin2hex(random_bytes(16)).'.'.$extension;
        $image->move($this->directory, $filename);

        return $filename;
    }

    public function path(string $filename): string
    {
        if (!preg_match('/^[a-f0-9]{32}\.(?:jpg|png|webp)$/D', $filename)) {
            throw new FileNotFoundException('Marketplace image');
        }

        return $this->directory.'/'.$filename;
    }

    public function remove(string $filename): void
    {
        $path = $this->path($filename);
        if (is_file($path) && !@unlink($path)) {
            $this->logger->warning('A marketplace image could not be removed.', ['filename' => $filename]);
        }
    }
}
