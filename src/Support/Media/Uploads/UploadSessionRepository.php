<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use Closure;

interface UploadSessionRepository
{
    public function create(UploadSession $session): void;

    public function find(UploadScope $scope, string $id): UploadSession;

    /** Short database-only mutation. Never perform network or file IO in this callback.
     * @param  Closure(UploadSession): UploadSession  $change
     */
    public function mutate(UploadScope $scope, string $id, Closure $change): UploadSession;

    public function putPart(UploadScope $scope, string $id, UploadPart $part): void;

    /** @return list<UploadPart> */
    public function parts(UploadScope $scope, string $id): array;

    /** @param list<UploadPart> $parts */
    public function replaceParts(UploadScope $scope, string $id, array $parts, int $expectedRevision): UploadSession;

    public function bindTemporary(UploadScope $scope, string $id, string $filename, string $fileKey): UploadSession;
}
