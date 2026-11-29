<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http\TusUploadController;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http\UploadRequestAuthorizer;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class TusTestAuthorizer implements UploadRequestAuthorizer
{
    public ?UploadScope $scope = null;

    public array $requests = [];

    public function resolve(Request $request, string $sessionId): ?UploadScope
    {
        $this->requests[] = [$request->getMethod(), $sessionId];

        return $this->scope;
    }
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fff-tus-http-'.Str::uuid();
    UploadSessionSchema::create(DB::connection()->getSchemaBuilder());
    $this->repo = new DatabaseUploadSessionRepository(DB::connection());
    $this->scope = new UploadScope('user:1', 'tenant:1', 'gallery', 'draft:1');
    $this->uploadOptions = new LocalUploadOptions($this->root, maxBytes: 32, maxChunkBytes: 4);
    $this->uploads = new LocalResumableUploads($this->repo, app(MediaOs::class), $this->uploadOptions);
    $this->authorizer = new TusTestAuthorizer;
    $this->authorizer->scope = $this->scope;
    app()->instance(LocalResumableUploads::class, $this->uploads);
    app()->instance(LocalUploadOptions::class, $this->uploadOptions);
    app()->instance(UploadRequestAuthorizer::class, $this->authorizer);
    // Production routing is deliberately application-owned; this exists in this test only.
    Route::any('/tus-test/{id}', TusUploadController::class);
    $this->send = function (string $method, string $id, string $body = '', array $extra = []) {
        $headers = ['HTTP_TUS_RESUMABLE' => '1.0.0', 'CONTENT_TYPE' => 'application/offset+octet-stream',
            'CONTENT_LENGTH' => (string) strlen($body), 'HTTP_UPLOAD_OFFSET' => '0', ...$extra];
        foreach ($headers as $name => $value) {
            if ($value === null) {
                unset($headers[$name]);
            }
        }

        return $this->call($method, '/tus-test/'.$id, [], [], [], $headers, $body);
    };
});

afterEach(function (): void {
    foreach (glob($this->root.'/*') ?: [] as $path) {
        unlink($path);
    }
    if (is_dir($this->root)) {
        rmdir($this->root);
    }
});

it('implements HTTP HEAD and streamed PATCH with authoritative offsets across reloads', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 6);
    ($this->send)('HEAD', $session->id)->assertOk()->assertHeader('Upload-Offset', '0')->assertHeader('Upload-Length', '6')
        ->assertHeader('Tus-Resumable', '1.0.0')->assertHeader('Cache-Control', 'no-store, private');
    ($this->send)('PATCH', $session->id, 'abc')->assertNoContent()->assertHeader('Upload-Offset', '3')->assertHeader('Upload-Expires');
    ($this->send)('HEAD', $session->id)->assertOk()->assertHeader('Upload-Offset', '3');
    ($this->send)('PATCH', $session->id, 'def', ['HTTP_UPLOAD_OFFSET' => '3'])->assertNoContent()->assertHeader('Upload-Offset', '6');
    ($this->send)('HEAD', $session->id)->assertOk()->assertHeader('Upload-Offset', '6')->assertHeader('Upload-Length', '6');
    expect(file_get_contents($this->root.'/'.$session->path))->toBe('abcdef')
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('uploaded')
        ->and($this->authorizer->requests)->toHaveCount(5);
});

it('checks application authorization for every request including OPTIONS and ignores client scope claims', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    $this->authorizer->scope = null;
    foreach (['HEAD', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        ($this->send)($method, $session->id, '', ['HTTP_X_OWNER' => 'user:1', 'HTTP_X_TENANT' => 'tenant:1'])
            ->assertForbidden()->assertHeaderMissing('Upload-Offset')->assertHeader('Cache-Control', 'no-store, private');
    }
    expect($this->authorizer->requests)->toHaveCount(4);
    $this->authorizer->scope = new UploadScope('other', 'tenant:1', 'gallery', 'draft:1');
    ($this->send)('HEAD', $session->id)->assertNotFound()->assertHeaderMissing('Upload-Length');
    expect(file_get_contents($this->root.'/'.$session->path))->toBe('');
});

it('denies requests when no authorizer is registered', function (): void {
    app()->offsetUnset(UploadRequestAuthorizer::class);
    ($this->send)('OPTIONS', (string) Str::uuid())->assertForbidden();
});

it('advertises only implemented extensions and ignores the version on OPTIONS', function (): void {
    ($this->send)('OPTIONS', (string) Str::uuid(), '', ['HTTP_TUS_RESUMABLE' => 'not-supported'])
        ->assertNoContent()->assertHeader('Tus-Version', '1.0.0')->assertHeader('Tus-Resumable', '1.0.0')
        ->assertHeader('Tus-Extension', 'checksum,termination,expiration')->assertHeader('Tus-Checksum-Algorithm', 'sha1,sha256')
        ->assertHeader('Tus-Max-Size', '32')->assertHeader('Cache-Control', 'no-store, private');
    ($this->send)('POST', (string) Str::uuid())->assertStatus(405);
});

it('rejects missing and unsupported versions without changing an upload', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    foreach ([null, '0.2.2', '1.0.0,0.2.2'] as $version) {
        ($this->send)('PATCH', $session->id, 'abc', ['HTTP_TUS_RESUMABLE' => $version])->assertStatus(412)->assertHeader('Tus-Version', '1.0.0');
    }
    expect($this->repo->find($this->scope, $session->id)->offset)->toBe(0);
});

it('validates offsets content type length limits and complete chunk bodies without partial writes', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 8);
    ($this->send)('PATCH', $session->id, 'abc', ['HTTP_UPLOAD_OFFSET' => '1'])->assertStatus(409);
    ($this->send)('PATCH', $session->id, 'abc', ['CONTENT_TYPE' => 'text/plain'])->assertStatus(415);
    ($this->send)('PATCH', $session->id, 'abc', ['CONTENT_LENGTH' => null])->assertStatus(411);
    foreach (['-1', '1.5', '1e2', '999999999999999999999999', '00'] as $invalid) {
        ($this->send)('PATCH', $session->id, 'abc', ['HTTP_UPLOAD_OFFSET' => $invalid])->assertBadRequest();
    }
    ($this->send)('PATCH', $session->id, 'abcde')->assertStatus(413);
    ($this->send)('PATCH', $session->id, 'ab', ['CONTENT_LENGTH' => '3'])->assertBadRequest();
    ($this->send)('PATCH', $session->id, 'abcd', ['CONTENT_LENGTH' => '3'])->assertBadRequest();
    expect($this->repo->find($this->scope, $session->id)->offset)->toBe(0)
        ->and(file_get_contents($this->root.'/'.$session->path))->toBe('');
});

it('verifies SHA1 and SHA256 checksums and discards mismatched chunks', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 6);
    ($this->send)('PATCH', $session->id, 'abc', ['HTTP_UPLOAD_CHECKSUM' => 'sha1 '.base64_encode(hash('sha1', 'wrong', true))])->assertStatus(460);
    expect($this->repo->find($this->scope, $session->id)->offset)->toBe(0);
    foreach (['md5 '.base64_encode(hash('md5', 'abc', true)), 'sha1 invalid', 'sha256 '.base64_encode('short')] as $invalid) {
        ($this->send)('PATCH', $session->id, 'abc', ['HTTP_UPLOAD_CHECKSUM' => $invalid])->assertBadRequest();
    }
    ($this->send)('PATCH', $session->id, 'abc', ['HTTP_UPLOAD_CHECKSUM' => 'sha1 '.base64_encode(hash('sha1', 'abc', true))])->assertNoContent();
    ($this->send)('PATCH', $session->id, 'def', ['HTTP_UPLOAD_OFFSET' => '3', 'HTTP_UPLOAD_CHECKSUM' => 'sha256 '.base64_encode(hash('sha256', 'def', true))])->assertNoContent();
    expect(file_get_contents($this->root.'/'.$session->path))->toBe('abcdef');
});

it('implements method override and termination while keeping terminated resources unavailable', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    ($this->send)('POST', $session->id, 'abc', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PATCH'])->assertNoContent()->assertHeader('Upload-Offset', '3');
    ($this->send)('POST', $session->id, '', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE'])->assertNoContent();
    expect(file_exists($this->root.'/'.$session->path))->toBeFalse();
    ($this->send)('HEAD', $session->id)->assertStatus(410)->assertHeaderMissing('Upload-Offset');
    ($this->send)('PATCH', $session->id, 'abc')->assertStatus(410);
});

it('reports expired consumed and unknown resources without revealing offsets', function (): void {
    $expired = $this->uploads->create($this->scope, 'expired.txt', 3);
    $this->repo->mutate($this->scope, $expired->id, fn ($session) => $session->evolve(['expiresAt' => new DateTimeImmutable('-1 second')]));
    ($this->send)('HEAD', $expired->id)->assertStatus(410)->assertHeaderMissing('Upload-Offset');
    ($this->send)('PATCH', $expired->id, 'abc')->assertStatus(410)->assertHeader('Upload-Expires');
    $accepted = $this->uploads->create($this->scope, 'accepted.txt', 0);
    $this->repo->mutate($this->scope, $accepted->id, fn ($session) => $session->evolve(['status' => 'accepted']));
    ($this->send)('DELETE', $accepted->id)->assertStatus(410);
    expect(file_exists($this->root.'/'.$accepted->path))->toBeTrue();
    ($this->send)('HEAD', (string) Str::uuid())->assertNotFound()->assertHeaderMissing('Upload-Offset');
});

it('accepts zero-byte no-op patches without allowing undeclared body data', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    ($this->send)('PATCH', $session->id)->assertNoContent()->assertHeader('Upload-Offset', '0');
    ($this->send)('PATCH', $session->id, 'x', ['CONTENT_LENGTH' => '0'])->assertBadRequest();
    ($this->send)('HEAD', $session->id)->assertOk()->assertHeader('Upload-Offset', '0')->assertHeader('Upload-Length', '0');
});
