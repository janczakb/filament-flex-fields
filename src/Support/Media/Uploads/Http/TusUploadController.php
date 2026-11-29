<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadChecksum;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSession;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Explicit opt-in transport. Applications own routes, authentication, CSRF/CORS and admission. */
final readonly class TusUploadController
{
    private const VERSION = '1.0.0';

    public function __construct(
        private LocalResumableUploads $uploads,
        private LocalUploadOptions $options,
        private ?UploadRequestAuthorizer $authorizer = null,
    ) {}

    public function __invoke(Request $request, string $id): Response
    {
        // This check is intentionally performed for OPTIONS and invalid protocol requests too.
        try {
            $scope = $this->authorizer?->resolve($request, $id);
        } catch (Throwable) {
            $scope = null;
        }
        if (! $scope instanceof UploadScope) {
            return $this->response(403);
        }

        $method = strtoupper($request->headers->get('X-HTTP-Method-Override') ?? $request->getMethod());
        if ($method === 'OPTIONS') {
            return $this->response(204, [
                'Allow' => 'HEAD, PATCH, DELETE, OPTIONS',
                'Tus-Extension' => 'checksum,termination,expiration',
                'Tus-Checksum-Algorithm' => 'sha1,sha256',
                'Tus-Max-Size' => (string) $this->options->maxBytes,
            ]);
        }
        if ($request->headers->get('Tus-Resumable') !== self::VERSION) {
            return $this->response(412);
        }
        if (! in_array($method, ['HEAD', 'PATCH', 'DELETE'], true)) {
            return $this->response(405, ['Allow' => 'HEAD, PATCH, DELETE, OPTIONS']);
        }

        $headers = [];
        try {
            $session = $this->uploads->retrieveOwnedSession($scope, $id);
            if ($method === 'PATCH') {
                $headers['Upload-Expires'] = $session->expiresAt->setTimezone(new \DateTimeZone('GMT'))->format('D, d M Y H:i:s \G\M\T');
            }
            if ($session->expiresAt->getTimestamp() <= time() || in_array($session->status, ['aborted', 'expired', 'accepted', 'completed'], true)) {
                return $this->response(410, $headers);
            }
            if ($method === 'HEAD') {
                return $this->response(200, ['Upload-Offset' => (string) $session->offset, 'Upload-Length' => (string) $session->bytes]);
            }
            if ($method === 'DELETE') {
                $this->uploads->abort($scope, $id);

                return $this->response(204);
            }

            return $this->patch($request, $scope, $session, $headers);
        } catch (MediaFailure $error) {
            $status = match ($error->reason) {
                'upload_session_not_found', 'upload_source_unavailable' => 404,
                'upload_session_expired' => 410,
                'upload_offset_conflict', 'upload_session_conflict' => 409,
                'upload_checksum_mismatch' => 460,
                'upload_chunk_rejected', 'upload_chunk_incomplete' => 400,
                default => 503,
            };

            return $this->response($status, $headers);
        } catch (HttpExceptionInterface $error) {
            return $this->response($error->getStatusCode(), $headers);
        } catch (InvalidArgumentException) {
            return $this->response(400, $headers);
        } catch (Throwable $error) {
            report($error);

            return $this->response(503, $headers);
        }
    }

    /** @param array<string, string> $headers */
    private function patch(Request $request, UploadScope $scope, UploadSession $session, array $headers): Response
    {
        if (strtolower(trim($request->headers->get('Content-Type') ?? '')) !== 'application/offset+octet-stream') {
            throw new HttpException(415);
        }
        $offset = $this->integerHeader($request, 'Upload-Offset', 400);
        $length = $this->integerHeader($request, 'Content-Length', 411);
        if ($offset !== $session->offset) {
            throw new HttpException(409);
        }
        if ($length > $this->options->maxChunkBytes || $length > $session->bytes - $offset) {
            throw new HttpException(413);
        }
        $checksum = $request->headers->has('Upload-Checksum')
            ? UploadChecksum::fromHeader($request->headers->get('Upload-Checksum') ?? '') : null;
        $stream = $request->getContent(asResource: true);
        if (! is_resource($stream)) {
            throw new HttpException(400);
        }
        if ($length === 0) {
            if (! in_array($session->status, ['uploading', 'uploaded'], true)) {
                throw new HttpException(409);
            }
            if (fread($stream, 1) !== '') {
                throw new HttpException(400);
            }
            if ($checksum !== null && ! hash_equals($checksum->digest, hash($checksum->algorithm, '', true))) {
                throw new HttpException(460);
            }
            $next = $session;
        } else {
            $next = $this->uploads->append($scope, $session->id, $offset, $stream, $length, $checksum);
        }

        return $this->response(204, [...$headers, 'Upload-Offset' => (string) $next->offset]);
    }

    private function integerHeader(Request $request, string $name, int $missingStatus): int
    {
        $value = $request->headers->get($name);
        if ($value === null) {
            throw new HttpException($missingStatus);
        }
        $maximum = (string) PHP_INT_MAX;
        if (! preg_match('/^(0|[1-9][0-9]*)$/D', $value) || strlen($value) > strlen($maximum)
            || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) {
            throw new HttpException(400);
        }

        return (int) $value;
    }

    /** @param array<string, string> $headers */
    private function response(int $status, array $headers = []): Response
    {
        return new Response('', $status, [...$headers, 'Tus-Resumable' => self::VERSION, 'Tus-Version' => self::VERSION, 'Cache-Control' => 'no-store, private']);
    }
}
