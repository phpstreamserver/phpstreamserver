<?php

declare(strict_types=1);

namespace PHPStreamServer\Symfony\Internal\Http;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableResourceStream;
use Amp\Http\Server\Response as AmpResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function Amp\delay;
use function PHPStreamServer\Core\streamOutput;

/**
 * @internal
 */
final class AmpHttpFactory
{
    public function createResponse(SymfonyResponse $symfonyResponse): AmpResponse
    {
        if ($symfonyResponse instanceof BinaryFileResponse) {
            if (!$symfonyResponse->isSuccessful()) {
                $symfonyResponse->headers->remove('Content-Length');
            }

            /** @psalm-suppress PossiblyNullFunctionCall, UndefinedThisPropertyFetch, UndefinedMethod */
            $body = (function (): ReadableIterableStream|ReadableResourceStream {
                $path = $this->file->getPathname();
                $tempFile = $this->tempFileObject;
                $source = $tempFile ?? $this->file;
                $offset = $this->offset;
                $length = $this->isSuccessful() ? $this->maxlen : 0;
                $chunkSize = $this->chunkSize;
                $delete = $this->deleteFileAfterSend;
                $cleanup = static fn(): bool => $delete && !$source instanceof \SplTempFileObject && \is_file($path) && \unlink($path);

                if ($tempFile === null && $offset === 0 && $length < 0) {
                    $file = new ReadableResourceStream(\fopen($path, 'r'), $chunkSize);
                    $file->onClose($cleanup);
                    return $file;
                }

                return new ReadableIterableStream((static function () use ($path, $tempFile, $offset, $length, $chunkSize, $cleanup): \Generator {
                    try {
                        $file = $length === 0 ? null : $tempFile ?? \fopen($path, 'r');
                        if ($file !== null && !$file instanceof \SplTempFileObject) {
                            if ($offset !== 0) {
                                \fseek($file, $offset);
                            }
                            $file = new ReadableResourceStream($file, $chunkSize);
                        }
                        $length = $length < 0 ? \PHP_INT_MAX : $length;
                        while ($file !== null && $length > 0) {
                            if ($tempFile && $tempFile->ftell() !== $offset) {
                                $tempFile->fseek($offset);
                            }
                            $limit = \min($length, $chunkSize);
                            $chunk = $tempFile ? (string) $tempFile->fread($limit) : $file->read(limit: $limit);
                            if ($chunk === null || ($chunk === '' && $tempFile)) {
                                break;
                            }
                            $offset += \strlen($chunk);
                            $length -= \strlen($chunk);
                            yield $chunk;
                            delay(0);
                        }
                    } finally {
                        $cleanup();
                    }
                })());
            })->bindTo($symfonyResponse, $symfonyResponse)();
        } elseif ($symfonyResponse instanceof StreamedResponse) {
            $symfonyResponse->headers->remove('Content-Length');
            $callback = $symfonyResponse->getCallback();
            $body = $callback === null ? '' : streamOutput($callback);
        } else {
            $body = (string) $symfonyResponse->getContent();
        }

        /**
         * @var array<non-empty-string, array<array-key, string>|string> $headers
         */
        $headers = $symfonyResponse->headers->all();

        return new AmpResponse(
            status: $symfonyResponse->getStatusCode(),
            headers: $headers,
            body: $body,
        );
    }
}
