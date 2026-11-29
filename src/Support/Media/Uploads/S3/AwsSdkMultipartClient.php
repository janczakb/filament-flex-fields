<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;
use Closure;
use DateTimeImmutable;
use Throwable;

/**
 * Optional bridge for an application-configured AWS SDK S3Client (also its R2 / MinIO endpoints).
 * No SDK is loaded or instantiated until the application selects this transport.
 */
final class AwsSdkMultipartClient implements MultipartClient
{
    public function __construct(private readonly object $client)
    {
        foreach (['getCommand', 'execute', 'createPresignedRequest'] as $method) {
            if (! is_callable([$client, $method])) {
                throw new MediaFailure('multipart_client', 'The multipart client must implement the AWS SDK S3 command API.');
            }
        }
    }

    public function create(string $bucket, string $key, array $metadata, bool $sha256): string
    {
        $args = ['Bucket' => $bucket, 'Key' => $key, 'ContentType' => 'application/octet-stream', 'Metadata' => $metadata];
        if ($sha256) {
            $args['ChecksumAlgorithm'] = 'SHA256';
        }
        $result = $this->execute('CreateMultipartUpload', $args);
        $id = $result['UploadId'] ?? null;
        if (! is_string($id) || $id === '' || strlen($id) > 2048) {
            throw new MediaFailure('multipart_provider', 'Storage returned an invalid multipart upload ID.');
        }

        return $id;
    }

    public function signPart(string $bucket, string $key, string $uploadId, int $number, int $bytes, DateTimeImmutable $expiresAt, ?string $sha256): array
    {
        $args = ['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $number, 'ContentLength' => $bytes];
        if ($sha256 !== null) {
            $args['ChecksumSHA256'] = $sha256;
        }
        try {
            $command = $this->invoke($this->client, 'getCommand', ['UploadPart', $args]);
            $request = $this->invoke($this->client, 'createPresignedRequest', [$command, $expiresAt]);
            if (! is_object($request)) {
                throw new MediaFailure('multipart_provider', 'Invalid signed storage request.');
            }
            $uri = $this->invoke($request, 'getUri');
            $url = is_object($uri) && is_callable([$uri, '__toString']) ? $this->invoke($uri, '__toString') : $uri;
            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                throw new MediaFailure('multipart_provider', 'Multipart storage signing requires HTTPS.');
            }
            $rawHeaders = $this->invoke($request, 'getHeaders');
            if (! is_array($rawHeaders)) {
                throw new MediaFailure('multipart_provider', 'Invalid signed storage headers.');
            }
            $headers = [];
            foreach ($rawHeaders as $name => $values) {
                if (! is_string($name) || in_array(strtolower($name), ['host', 'content-length'], true)) {
                    continue;
                }
                if (! is_array($values) || count($values) !== 1 || ! is_string($values[0] ?? null)) {
                    throw new MediaFailure('multipart_provider', 'Invalid signed storage header.');
                }
                $headers[$name] = $values[0];
            }

            return ['url' => $url, 'headers' => $headers];
        } catch (Throwable $error) {
            throw new MediaFailure('multipart_provider', 'Unable to sign a storage part.', $error);
        }
    }

    public function listParts(string $bucket, string $key, string $uploadId, int $marker): ?MultipartPage
    {
        try {
            $result = $this->execute('ListParts', ['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId, 'PartNumberMarker' => $marker, 'MaxParts' => 1000]);
        } catch (MediaFailure $error) {
            if ($this->missing($error->getPrevious(), ['NoSuchUpload'])) {
                return null;
            }
            throw $error;
        }
        $rawParts = $result['Parts'] ?? [];
        if (! is_array($rawParts) || count($rawParts) > 1000) {
            throw new MediaFailure('multipart_provider', 'Storage returned an invalid parts page.');
        }
        $parts = [];
        foreach ($rawParts as $part) {
            if (! is_array($part) || ! is_int($part['PartNumber'] ?? null) || ! is_string($part['ETag'] ?? null)
                || (isset($part['ChecksumSHA256']) && ! is_string($part['ChecksumSHA256']))) {
                throw new MediaFailure('multipart_provider', 'Storage returned an invalid part.');
            }
            // The AWS PHP SDK can preserve the XML long (Size) as a decimal string.
            $bytes = $part['Size'] ?? null;
            if (is_string($bytes) && preg_match('/^[1-9][0-9]{0,9}$/D', $bytes)) {
                $bytes = (int) $bytes;
            }
            if (! is_int($bytes) || $bytes < 1 || $bytes > 5368709120) {
                throw new MediaFailure('multipart_provider', 'Storage returned an invalid part size.');
            }
            $parts[] = new UploadPart($part['PartNumber'], $bytes, $part['ETag'], $part['ChecksumSHA256'] ?? null);
        }
        $next = ($result['IsTruncated'] ?? false) === true ? ($result['NextPartNumberMarker'] ?? null) : null;
        if ($next !== null && ! is_int($next)) {
            throw new MediaFailure('multipart_provider', 'Storage returned an invalid parts cursor.');
        }
        if (($result['IsTruncated'] ?? false) === true && $next === null) {
            throw new MediaFailure('multipart_provider', 'Storage omitted the next parts cursor.');
        }

        return new MultipartPage($parts, $next);
    }

    public function complete(string $bucket, string $key, string $uploadId, array $parts): void
    {
        $list = [];
        foreach ($parts as $part) {
            $item = ['PartNumber' => $part->number, 'ETag' => $part->etag];
            if ($part->checksum !== null) {
                $item['ChecksumSHA256'] = $part->checksum;
            }
            $list[] = $item;
        }
        // The SDK parses embedded errors even when S3 responds HTTP 200.
        $this->execute('CompleteMultipartUpload', ['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId, 'MultipartUpload' => ['Parts' => $list]]);
    }

    public function abort(string $bucket, string $key, string $uploadId): void
    {
        try {
            $this->execute('AbortMultipartUpload', ['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (MediaFailure $error) {
            if (! $this->missing($error->getPrevious(), ['NoSuchUpload'])) {
                throw $error;
            }
        }
    }

    public function head(string $bucket, string $key): ?MultipartObject
    {
        try {
            $result = $this->execute('HeadObject', ['Bucket' => $bucket, 'Key' => $key]);
        } catch (MediaFailure $error) {
            if ($this->missing($error->getPrevious(), ['NoSuchKey', 'NotFound'])) {
                return null;
            }
            throw $error;
        }
        if (! is_int($result['ContentLength'] ?? null) || ! is_string($result['ETag'] ?? null) || ! is_array($result['Metadata'] ?? null)) {
            throw new MediaFailure('multipart_provider', 'Storage returned invalid object metadata.');
        }
        $metadata = [];
        foreach ($result['Metadata'] as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $metadata[strtolower($name)] = $value;
            }
        }

        return new MultipartObject($result['ContentLength'], $result['ETag'], $metadata, is_string($result['VersionId'] ?? null) ? $result['VersionId'] : null);
    }

    /**
     * @param  array<string,mixed>  $args
     * @return array<string,mixed>
     */
    private function execute(string $operation, array $args): array
    {
        try {
            $command = $this->invoke($this->client, 'getCommand', [$operation, $args]);
            $result = $this->invoke($this->client, 'execute', [$command]);
            if (is_object($result)) {
                $result = $this->invoke($result, 'toArray');
            }
            if (! is_array($result)) {
                throw new MediaFailure('multipart_provider', 'Invalid storage response.');
            }

            return $result;
        } catch (Throwable $error) {
            throw new MediaFailure('multipart_provider', 'The storage operation did not complete.', $error);
        }
    }

    /** @param list<mixed> $args */
    private function invoke(object $object, string $method, array $args = []): mixed
    {
        if (! is_callable([$object, $method])) {
            throw new MediaFailure('multipart_client', 'Unsupported storage client method.');
        }

        return Closure::fromCallable([$object, $method])(...$args);
    }

    /** @param list<string> $codes */
    private function missing(?Throwable $error, array $codes): bool
    {
        return $error !== null && is_callable([$error, 'getAwsErrorCode']) && in_array($this->invoke($error, 'getAwsErrorCode'), $codes, true);
    }
}
