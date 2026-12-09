<?php

declare(strict_types=1);

namespace Zeroseven\Pictureino\Utility;

use TYPO3\CMS\Core\Imaging\GraphicalFunctions;
use TYPO3\CMS\Core\Imaging\ImageManipulation\Area;
use TYPO3\CMS\Core\Imaging\ImageManipulation\CropVariantCollection;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\FileReference;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Service\ImageService;

class ImageUtility
{
    protected ImageService $imageService;
    protected FileInterface $file;
    protected ?array $processedFiles = null;
    protected ?bool $webpSupported = null;
    protected ?CropVariantCollection $cropVariantCollection = null;
    protected ?string $cropVariant = null;

    public function __construct()
    {
        $this->imageService = GeneralUtility::makeInstance(ImageService::class);
    }

    protected function isWebpSupported(): bool
    {
        // Fallback for TYPO3 12, @phpstan-ignore-next-line
        if (!method_exists(GraphicalFunctions::class, 'webpSupportAvailable')) {
            return $this->webpSupported ??= in_array('webp', GeneralUtility::trimExplode(',', $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] ?? ''), true);
        }

        return $this->webpSupported ??= (bool) GeneralUtility::makeInstance(GraphicalFunctions::class)->webpSupportAvailable();
    }

    public function getFile(): FileInterface
    {
        return $this->file;
    }

    /** @throws \Exception */
    public function setFile(?string $src = null, mixed $image = null, ?bool $treatIdAsReference = null): self
    {
        if (('' === $src && null === $image) || ('' !== $src && null !== $image)) {
            throw new \Exception('You must either specify a string src or a File object.', 1382284104);
        }

        $this->file = $this->imageService->getImage($src, $image, $treatIdAsReference);

        if ($this->file instanceof FileReference && $this->file->hasProperty('crop') && $crop = $this->file->getProperty('crop')) {
            $this->cropVariantCollection = CropVariantCollection::create($crop);
        }

        return $this;
    }

    public function getCropArea(): ?Area
    {
        if ($this->cropVariant && $area = $this->cropVariantCollection?->getCropArea($this->cropVariant)) {
            return $area->isEmpty() ? null : $area;
        }

        return null;
    }

    public function getFocusArea(): ?Area
    {
        if ($this->cropVariant && $area = $this->cropVariantCollection?->getFocusArea($this->cropVariant)) {
            return $area->isEmpty() ? null : $area;
        }

        return null;
    }

    /**
     * Short hash of the file content and its crop settings. Part of the request config, so browsers do not reuse
     * cached image requests after the file has been replaced or the crop/focus area has been changed.
     */
    public function getRevision(): string
    {
        return substr(md5(json_encode([
            $this->file->getSha1(),
            $this->file instanceof FileReference && $this->file->hasProperty('crop') ? $this->file->getProperty('crop') : null,
        ])), 0, 8);
    }

    public function setCropVariant(string $cropVariant): self
    {
        $this->cropVariant = $cropVariant;

        return $this;
    }

    protected function calculateFocus(float $offset, float $size): int
    {
        if ($size >= 1.0) {
            return 0;
        }

        $focus = ($offset / (1.0 - $size)) * 200 - 100;

        return max(-100, min(100, (int) round($focus)));
    }

    public function processImage(int|string|null $width = null, int|string|null $height = null, ?bool $forceWebp = null, ?array $processingInstructions = []): ProcessedFile
    {
        if ($forceWebp && $this->isWebpSupported()) {
            $processingInstructions['fileExtension'] = 'webp';
        }

        if ($width) {
            $processingInstructions['width'] = $width . 'c';
        }

        if ($height) {
            $processingInstructions['height'] = $height . 'c';
        }

        if ($cropArea = $this->getCropArea()) {
            $processingInstructions['crop'] = $cropArea->makeAbsoluteBasedOnFile($this->file);
        }

        if ($focusArea = $this->getFocusArea()) {
            $processingInstructions['width'] = $width . 'c' . $this->calculateFocus($focusArea->getOffsetLeft(), $focusArea->getWidth());
            $processingInstructions['height'] = $height . 'c' . $this->calculateFocus($focusArea->getOffsetTop(), $focusArea->getHeight());
        }

        return $this->processedFiles[] = $this->imageService->applyProcessingInstructions($this->file, $processingInstructions);
    }

    /** @throws \Exception */
    public function getUrl(?ProcessedFile $processedFile = null): string
    {
        $processedFile ??= $this->getLastProcessedFile();

        if (null === $processedFile) {
            throw new \Exception('No processed file. Please call "processImage" method, to process an image file', 1382284106);
        }

        return $this->imageService->getImageUri($processedFile, true);
    }

    /** @throws \Exception */
    public function getProperty(string $property, ?ProcessedFile $processedFile = null): ?string
    {
        $processedFile ??= $this->getLastProcessedFile();

        if ($processedFile && $processedFile->hasProperty($property) && $value = $processedFile->getProperty($property)) {
            return (string) $value;
        }

        if (($cropArea = $this->getCropArea())
            && ($absoluteCropArea = $cropArea->makeAbsoluteBasedOnFile($this->file)->asArray())
            && !empty($absoluteCropArea[$property])) {
            return (string) $absoluteCropArea[$property];
        }

        if ($this->file->hasProperty($property) && $value = $this->file->getProperty($property)) {
            return (string) $value;
        }

        return null;
    }

    public function getLastProcessedFile(): ?ProcessedFile
    {
        if (null === $this->processedFiles) {
            return null;
        }

        return end($this->processedFiles);
    }

    public function getProcessedFiles(): ?array
    {
        return $this->processedFiles;
    }
}
