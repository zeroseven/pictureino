<?php

declare(strict_types=1);

namespace Zeroseven\Pictureino\Utility;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\TagBuilder;
use Zeroseven\Pictureino\Entity\AspectRatio;

class TagUtility implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const PLACEHOLDER_PARAMETERS = '-quality 40';
    protected const MAX_INLINE_BYTES = 32768;
    protected const FALLBACK_IMAGE = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    protected string $config;
    protected ImageUtility $imageUtility;
    protected AspectRatioUtility $aspectRatioUtility;
    protected array $attributes = [];
    protected ?string $title = null;
    protected ?string $alt = null;
    protected ?string $class = null;
    protected bool $inlineSources = false;
    private array $reportedInlineFailures = [];

    public function __construct(string $config, ImageUtility $imageUtility, AspectRatioUtility $aspectRatioUtility)
    {
        $this->config = $config;
        $this->imageUtility = $imageUtility;
        $this->aspectRatioUtility = $aspectRatioUtility;
    }

    public function setInlineSources(bool $value): self
    {
        $this->inlineSources = $value;

        return $this;
    }

    public function addAttribute(string $attribute, ?string $value = null): self
    {
        null === $value || $this->attributes[$attribute] = $value;

        return $this;
    }

    public function getAttribute(string $attribute): ?string
    {
        return $this->attributes[$attribute] ?? null;
    }

    public function getDataAttributes(): array
    {
        return array_filter($this->attributes, fn ($key) => str_starts_with($key, 'data-'), ARRAY_FILTER_USE_KEY);
    }

    protected function renderImageUrl(): string
    {
        if (!$this->inlineSources || !($processedFile = $this->imageUtility->getLastProcessedFile())) {
            return $this->imageUtility->getUrl();
        }

        try {
            if (!$processedFile->exists()) {
                return $this->renderInlineFallback($processedFile, 'File is missing');
            }

            $size = $processedFile->getSize();
            if ($size <= 0 || $size > static::MAX_INLINE_BYTES) {
                return $this->renderInlineFallback($processedFile, 'File size is outside the inline limit', $size);
            }

            $mimeType = $processedFile->getMimeType();
            if (!str_starts_with($mimeType, 'image/')) {
                return $this->renderInlineFallback($processedFile, 'File is not an image', $size);
            }

            // Size metadata can be stale after a file replacement. Bound the actual read too.
            $contents = @file_get_contents($processedFile->getForLocalProcessing(false), false, null, 0, static::MAX_INLINE_BYTES + 1);
            if (false === $contents || '' === $contents) {
                return $this->renderInlineFallback($processedFile, 'File could not be read', $size);
            }
            if (strlen($contents) > static::MAX_INLINE_BYTES) {
                return $this->renderInlineFallback($processedFile, 'File contents exceed the inline limit', $size);
            }

            return sprintf('data:%s;base64,%s', $mimeType, base64_encode($contents));
        } catch (\Throwable $exception) {
            return $this->renderInlineFallback($processedFile, get_class($exception) . ': ' . $exception->getMessage());
        }
    }

    protected function renderInlineFallback(ProcessedFile $processedFile, string $reason, ?int $size = null): string
    {
        $key = $processedFile->getUid() . ':' . $processedFile->getOriginalFile()->getUid() . ':' . $reason;
        if (!isset($this->reportedInlineFailures[$key])) {
            $this->reportedInlineFailures[$key] = true;
            try {
                $this->logger ??= GeneralUtility::makeInstance(LogManager::class)->getLogger(self::class);
                $this->logger->error('Rejected unsafe Pictureino inline placeholder: {reason}', [
                    'reason' => $reason,
                    'original_uid' => $processedFile->getOriginalFile()->getUid(),
                    'processed_uid' => $processedFile->getUid(),
                    'file_size' => $size,
                    'inline_limit' => static::MAX_INLINE_BYTES,
                    'processing_instructions' => array_intersect_key($processedFile->getProcessingConfiguration(), array_flip([
                        'width', 'height', 'maxWidth', 'maxHeight', 'fileExtension',
                    ])),
                ]);
            } catch (\Throwable) {
                // An unavailable log writer must not prevent rendering the lightweight fallback.
            }
        }

        return static::FALLBACK_IMAGE;
    }

    protected function renderSource(int $breakpoint, AspectRatio $ratio, int $width): string
    {
        $height = $width ? $ratio->getHeight($width) : null;
        $this->imageUtility->processImage($width, $height, null, [
            'additionalParameters' => self::PLACEHOLDER_PARAMETERS,
        ]);

        $source = GeneralUtility::makeInstance(TagBuilder::class, 'source');
        $source->addAttribute('media', '(min-width: ' . $breakpoint . 'px)');
        $source->addAttribute('srcset', $this->renderImageUrl());
        $source->addAttribute('width', $this->imageUtility->getProperty('width'));
        $source->addAttribute('height', $this->imageUtility->getProperty('height'));

        if ($mimetype = $this->imageUtility->getProperty('mimetype')) {
            $source->addAttribute('type', $mimetype);
        }

        return $source->render();
    }

    public function renderImg(int $width): string
    {
        $firstAspect = $this->aspectRatioUtility->getFirstAspectRatio();
        $height = $width && $firstAspect ? $firstAspect->getHeight($width) : null;

        $this->imageUtility->processImage($width, $height, null, [
            'additionalParameters' => self::PLACEHOLDER_PARAMETERS,
        ]);

        $img = GeneralUtility::makeInstance(TagBuilder::class, 'img');
        $img->addAttribute('src', $this->renderImageUrl());
        $img->addAttribute('width', $this->imageUtility->getProperty('width'));
        $img->addAttribute('height', $this->imageUtility->getProperty('height'));

        $this->getAttribute('title') || $this->addAttribute('title', $this->imageUtility->getProperty('title'));
        $this->getAttribute('alt') || $this->addAttribute('alt', $this->imageUtility->getProperty('alternative') ?? '');

        foreach ($this->attributes as $key => $value) {
            null === $value || $img->addAttribute($key, $value);
        }

        return $img->render();
    }

    public function renderPicture(int $width): string
    {
        $tag = GeneralUtility::makeInstance(TagBuilder::class, 'picture');
        $aspectRatios = $this->aspectRatioUtility->getAspectRatios();
        $children = [];

        krsort($aspectRatios);

        foreach ($aspectRatios as $breakpoint => $ratio) {
            $breakpoint > 0 && ($children[] = $this->renderSource($breakpoint, $ratio, $width));
        }

        $children[] = $this->renderImg($width);

        $tag->setContent(implode("\n", $children));

        return $tag->render();
    }

    public function renderWrap(string $content): string
    {
        $tag = GeneralUtility::makeInstance(TagBuilder::class, 'pictureino-wrap');
        $tag->setContent($content);
        $tag->addAttribute('data-loading', null);
        $tag->addAttribute('data-config', $this->config);

        return $tag->render();
    }

    public function structuredData(int $width): string
    {
        $processedFile = $this->imageUtility->processImage($width, null, true);

        $script = GeneralUtility::makeInstance(TagBuilder::class, 'script');
        $script->addAttribute('type', 'application/ld+json');
        $script->setContent(json_encode(array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'ImageObject',
            'contentUrl' => $this->imageUtility->getUrl(),
            'width' => $this->imageUtility->getProperty('width'),
            'height' => $this->imageUtility->getProperty('height'),
            'caption' => $this->getAttribute('title') ?? $this->getAttribute('alt') ?? $this->imageUtility->getProperty('title') ?? $this->imageUtility->getProperty('alternative'),
            'encodingFormat' => $processedFile->getMimeType(),
        ])));

        return $script->render();
    }
}
