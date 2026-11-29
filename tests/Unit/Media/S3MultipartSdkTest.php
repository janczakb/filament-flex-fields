<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\AwsSdkMultipartClient;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;

final class S3MultipartSdkFakeException extends RuntimeException
{
    public function getAwsErrorCode(): string
    {
        return $this->getMessage();
    }
}

final class S3MultipartSdkFake
{
    public array $commands = [];

    public array $results = [];

    public array $headers = ['Host' => ['bucket.example'], 'Content-Length' => ['2'], 'x-amz-checksum-sha256' => ['checksum']];

    public string $url = 'https://bucket.example/signed';

    public function getCommand(string $operation, array $args): object
    {
        $this->commands[] = [$operation, $args];

        return (object) ['operation' => $operation, 'args' => $args];
    }

    public function execute(object $command): object
    {
        $result = $this->results[$command->operation] ?? [];
        if ($result instanceof Throwable) {
            throw $result;
        }

        return new class($result)
        {
            public function __construct(private array $result) {}

            public function toArray(): array
            {
                return $this->result;
            }
        };
    }

    public function createPresignedRequest(object $command, DateTimeImmutable $expiresAt): object
    {
        return new class($this->headers, $this->url)
        {
            public function __construct(private array $headers, private string $url) {}

            public function getUri(): string
            {
                return $this->url;
            }

            public function getHeaders(): array
            {
                return $this->headers;
            }
        };
    }
}

it('uses SDK commands and returns only browser-settable signed headers without loading the real SDK', function (): void {
    $sdk = new S3MultipartSdkFake;
    $client = new AwsSdkMultipartClient($sdk);
    $sdk->results['CreateMultipartUpload'] = ['UploadId' => 'provider-id'];
    expect($client->create('private', 'server/key', ['flex-upload-session' => 'server-session'], true))->toBe('provider-id');
    expect($sdk->commands[0])->toBe(['CreateMultipartUpload', [
        'Bucket' => 'private', 'Key' => 'server/key', 'ContentType' => 'application/octet-stream',
        'Metadata' => ['flex-upload-session' => 'server-session'], 'ChecksumAlgorithm' => 'SHA256',
    ]]);
    $signed = $client->signPart('private', 'server/key', 'provider-id', 1, 2, new DateTimeImmutable('+5 minutes'), 'checksum');
    expect($signed)->toBe(['url' => 'https://bucket.example/signed', 'headers' => ['x-amz-checksum-sha256' => 'checksum']])
        ->and($sdk->commands[1][1])->toBe(['Bucket' => 'private', 'Key' => 'server/key', 'UploadId' => 'provider-id', 'PartNumber' => 1, 'ContentLength' => 2, 'ChecksumSHA256' => 'checksum']);
    $sdk->url = 'http://insecure.example';
    expect(fn () => $client->signPart('private', 'server/key', 'provider-id', 1, 2, new DateTimeImmutable, null))->toThrow(MediaFailure::class);
});

it('translates paginated ListParts and preserves ETags and provider checksums verbatim', function (): void {
    $sdk = new S3MultipartSdkFake;
    $client = new AwsSdkMultipartClient($sdk);
    $sdk->results['ListParts'] = ['Parts' => [['PartNumber' => 2, 'Size' => 2, 'ETag' => '"opaque"', 'ChecksumSHA256' => 'base64']], 'IsTruncated' => true, 'NextPartNumberMarker' => 2];
    $page = $client->listParts('private', 'server/key', 'provider-id', 1);
    expect($page->parts[0]->etag)->toBe('"opaque"')->and($page->nextMarker)->toBe(2)
        ->and($sdk->commands[0][1]['PartNumberMarker'])->toBe(1)
        ->and($sdk->commands[0][1]['MaxParts'])->toBe(1000);
    $client->complete('private', 'server/key', 'provider-id', $page->parts);
    expect($sdk->commands[1][1]['MultipartUpload']['Parts'])->toBe([['PartNumber' => 2, 'ETag' => '"opaque"', 'ChecksumSHA256' => 'base64']]);
});

it('distinguishes missing uploads from denied requests and SDK-parsed completion errors', function (): void {
    $sdk = new S3MultipartSdkFake;
    $client = new AwsSdkMultipartClient($sdk);
    $sdk->results['ListParts'] = new S3MultipartSdkFakeException('NoSuchUpload');
    $sdk->results['AbortMultipartUpload'] = new S3MultipartSdkFakeException('NoSuchUpload');
    $sdk->results['HeadObject'] = new S3MultipartSdkFakeException('NotFound');
    expect($client->listParts('b', 'k', 'id', 0))->toBeNull()->and($client->head('b', 'k'))->toBeNull();
    $client->abort('b', 'k', 'id');
    $sdk->results['ListParts'] = new S3MultipartSdkFakeException('AccessDenied');
    $sdk->results['CompleteMultipartUpload'] = new S3MultipartSdkFakeException('InvalidPart');
    expect(fn () => $client->listParts('b', 'k', 'id', 0))->toThrow(MediaFailure::class)
        ->and(fn () => $client->complete('b', 'k', 'id', [new UploadPart(1, 2, 'etag')]))->toThrow(MediaFailure::class);
});

it('reads the decimal size returned for S3 ListParts long values', function (): void {
    $sdk = new S3MultipartSdkFake;
    $client = new AwsSdkMultipartClient($sdk);
    $sdk->results['ListParts'] = ['Parts' => [['PartNumber' => 1, 'Size' => '5242880', 'ETag' => '"opaque"']]];
    expect($client->listParts('private', 'server/key', 'provider-id', 0)->parts[0]->bytes)->toBe(5242880);

    foreach (['0', '1.5', '5e6', ' 5242880', '5368709121', '9223372036854775808'] as $invalid) {
        $sdk->results['ListParts']['Parts'][0]['Size'] = $invalid;
        expect(fn () => $client->listParts('private', 'server/key', 'provider-id', 0))->toThrow(MediaFailure::class);
    }
});

it('normalizes private object provenance and rejects malformed storage responses', function (): void {
    $sdk = new S3MultipartSdkFake;
    $client = new AwsSdkMultipartClient($sdk);
    $sdk->results['HeadObject'] = ['ContentLength' => 2, 'ETag' => 'etag', 'Metadata' => ['Flex-Upload-Session' => 'id'], 'VersionId' => 'version'];
    $object = $client->head('b', 'k');
    expect($object->metadata)->toBe(['flex-upload-session' => 'id'])->and($object->versionId)->toBe('version');
    $sdk->results['ListParts'] = ['IsTruncated' => true];
    expect(fn () => $client->listParts('b', 'k', 'id', 0))->toThrow(MediaFailure::class);
    $sdk->results['HeadObject'] = ['ContentLength' => '2'];
    expect(fn () => $client->head('b', 'k'))->toThrow(MediaFailure::class)
        ->and(fn () => new AwsSdkMultipartClient(new stdClass))->toThrow(MediaFailure::class);
});
