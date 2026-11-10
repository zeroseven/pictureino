<?php

declare(strict_types=1);

namespace Zeroseven\Pictureino\Tests\Unit\Utility;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use Zeroseven\Pictureino\Utility\AspectRatioUtility;
use Zeroseven\Pictureino\Utility\ImageUtility;
use Zeroseven\Pictureino\Utility\TagUtility;

final class TagUtilityTest extends TestCase
{
    private const SMALL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a7X8AAAAASUVORK5CYII=';

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'pictureino-test-');
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testSmallThumbnailIsInlined(): void
    {
        $contents = base64_decode(self::SMALL_PNG, true);
        file_put_contents($this->path, $contents);
        $file = $this->file(strlen($contents));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertSame('data:image/png;base64,' . self::SMALL_PNG, $this->utility($file, $logger)->source());
    }

    public function testOversizedOriginalIsNotReadAndIsLoggedOnlyOncePerTag(): void
    {
        $file = $this->file(12490403);
        $file->expects(self::never())->method('getForLocalProcessing');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), self::callback(
            static fn (array $context): bool => 5296 === $context['original_uid']
                && 7683767 === $context['processed_uid']
                && 12490403 === $context['file_size']
                && $context['processing_instructions'] === ['width' => '80c1', 'height' => '80c1']
        ));
        $utility = $this->utility($file, $logger);

        $this->assertLightweightFallback($utility->source());
        $this->assertLightweightFallback($utility->source());
    }

    public function testMissingFileDoesNotAttemptToReadContents(): void
    {
        $file = $this->file(100, false);
        $file->expects(self::never())->method('getSize');
        $file->expects(self::never())->method('getForLocalProcessing');

        $this->assertLightweightFallback($this->utility($file)->source());
    }

    public function testActualContentsAreLimitedWhenMetadataUnderstatesTheSize(): void
    {
        file_put_contents($this->path, str_repeat('x', 32868));

        $this->assertLightweightFallback($this->utility($this->file(100))->source());
    }

    public function testFileAtTheSizeLimitIsInlined(): void
    {
        $contents = str_repeat('x', 32768);
        file_put_contents($this->path, $contents);
        $url = $this->utility($this->file(32768))->source();

        self::assertSame('data:image/png;base64,' . base64_encode($contents), $url);
    }

    public function testFileDisappearingAfterExistenceCheckUsesFallback(): void
    {
        unlink($this->path);

        $this->assertLightweightFallback($this->utility($this->file(100))->source());
    }

    public function testProcessingErrorDoesNotBreakRendering(): void
    {
        $file = $this->file(100, true, new \RuntimeException('Processing failed'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), self::callback(
            static fn (array $context): bool => str_contains($context['reason'], 'Processing failed')
        ));

        $this->assertLightweightFallback($this->utility($file, $logger)->source());
    }

    public function testEmptyFileIsNotRead(): void
    {
        $file = $this->file(0);
        $file->expects(self::never())->method('getForLocalProcessing');

        $this->assertLightweightFallback($this->utility($file)->source());
    }

    public function testLogWriterFailureDoesNotBreakRendering(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willThrowException(new \RuntimeException('Logging unavailable'));

        $this->assertLightweightFallback($this->utility($this->file(12490403), $logger)->source());
    }

    public function testExternalImageUrlsDoNotReadContents(): void
    {
        $file = $this->file(12490403);
        $file->expects(self::never())->method('exists');
        $file->expects(self::never())->method('getForLocalProcessing');
        $utility = $this->utility($file);
        $utility->setInlineSources(false);

        self::assertSame('/image.png', $utility->source());
    }

    public function testTwoLargeOriginalsProduceSmallImageTags(): void
    {
        $file = $this->file(12490403);
        $file->expects(self::never())->method('getForLocalProcessing');
        $utility = $this->utility($file);
        $html = $utility->renderImg(80) . $utility->renderImg(80);

        self::assertSame(2, substr_count($html, '<img'));
        self::assertSame(2, substr_count($html, 'data:image/gif;base64,'));
        self::assertLessThan(1024, strlen($html));
    }

    private function assertLightweightFallback(string $url): void
    {
        self::assertStringStartsWith('data:image/gif;base64,', $url);
        self::assertLessThan(128, strlen($url));
        self::assertNotFalse(getimagesizefromstring(base64_decode(substr($url, strlen('data:image/gif;base64,')), true)));
    }

    private function file(int $size, bool $exists = true, ?\Throwable $readError = null): ProcessedFile
    {
        $original = $this->createMock(File::class);
        $original->method('getUid')->willReturn(5296);
        $file = $this->createMock(ProcessedFile::class);
        $file->method('getOriginalFile')->willReturn($original);
        $file->method('getUid')->willReturn(7683767);
        $file->method('exists')->willReturn($exists);
        $file->method('getSize')->willReturn($size);
        $file->method('getMimeType')->willReturn('image/png');
        $file->method('getProcessingConfiguration')->willReturn(['width' => '80c1', 'height' => '80c1']);
        if ($readError) {
            $file->method('getForLocalProcessing')->willThrowException($readError);
        } else {
            $file->method('getForLocalProcessing')->willReturn($this->path);
        }

        return $file;
    }

    private function utility(ProcessedFile $file, ?LoggerInterface $logger = null): TagUtility
    {
        $imageUtility = $this->createMock(ImageUtility::class);
        $imageUtility->method('getLastProcessedFile')->willReturn($file);
        $imageUtility->method('processImage')->willReturn($file);
        $imageUtility->method('getUrl')->willReturn('/image.png');
        $imageUtility->method('getProperty')->willReturnMap([['width', null, '80'], ['height', null, '80']]);
        $ratios = $this->createMock(AspectRatioUtility::class);
        $utility = new class('', $imageUtility, $ratios) extends TagUtility {
            public function source(): string
            {
                return $this->renderImageUrl();
            }
        };
        $utility->setInlineSources(true);
        $utility->setLogger($logger ?? $this->createMock(LoggerInterface::class));

        return $utility;
    }
}
