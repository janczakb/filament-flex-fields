---
title: "Amazon S3 storage and Multipart uploads"
sidebarTitle: "S3 storage and Multipart"
description: "Store FLEX File Uploads on private Amazon S3, configure signed previews and queued conversions, or upload large files directly with S3 Multipart."
icon: "cloud"
canonical: "https://flex-fields.bjanczak.com/docs/file-upload-s3"
---

Use Amazon S3 for private documents, image galleries and media that must be available to both your web application and queue workers.

| What you need | Start here |
| --- | --- |
| Store files and show private previews in an existing FLEX field | [Configure an S3 disk](#configure-a-private-s3-disk) |
| Store image originals and generate thumbnails in a worker | [Queue image conversions](#queue-image-conversions) |
| Send large files directly from the browser to S3 and resume missing parts | [Direct uploads with S3 Multipart](#direct-uploads-with-s3-multipart) |
| Resume uploads through your Laravel server | [Resumable chunk uploads](/docs/file-upload-resumable-uploads) |

## Configure a private S3 disk

Install Laravel's S3 filesystem adapter if your application does not already have it:

```bash
composer require league/flysystem-aws-s3-v3 "^3.0"
```

Create a bucket, keep **Block Public Access** enabled and leave **Object Ownership** set to **Bucket owner enforced**. Grant your application role access to the bucket and the prefixes it uses. Use the same permissions on any workers that read originals, write variants or clean up temporary files. [AWS S3 Object Ownership](https://docs.aws.amazon.com/AmazonS3/latest/userguide/about-object-ownership.html)

Add a disk in `config/filesystems.php`:

```php
'media-s3' => [
    'driver' => 's3',
    'region' => env('AWS_DEFAULT_REGION', 'eu-north-1'),
    'bucket' => env('AWS_MEDIA_BUCKET'),
    'visibility' => 'private',
    'throw' => true,
    'options' => [
        'ACL' => 'bucket-owner-full-control',
    ],
    'retain_visibility' => false,
],
```

```dotenv
AWS_DEFAULT_REGION=eu-north-1
AWS_MEDIA_BUCKET=your-private-media-bucket
```

The AWS SDK resolves credentials from its standard credential chain. Use an IAM role on AWS or a local AWS profile during development. The disk options above let Laravel write and copy private objects on a bucket that disables object ACL changes. Use them on any additional private S3 disks you configure for FLEX staging or conversion journals. [AWS SDK for PHP credential providers](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials.html)

Run the storage probe in the same environment as your application:

```bash
php artisan fff:media:probe --write --disk=media-s3
```

The probe writes a small private object, reads it back and removes it. Check the result before wiring a field or running a worker.

## Store documents with File Upload

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;

FlexFileUpload::make('contract')
    ->disk('media-s3')
    ->directory('contracts')
    ->visibility('private')
    ->acceptedFileTypes(['application/pdf'])
    ->maxSize(25 * 1024)
    ->openable()
    ->downloadable();
```

`maxSize()` uses KiB. This field accepts one PDF up to 25 MiB and saves its storage path through the normal form workflow. Store the path in a nullable string column. A multiple field can use a JSON column with an array cast, or a separate relation using the [gallery recipe](/docs/file-upload-gallery-recipe).

FLEX generates temporary links for private previews and downloads. Keep durable model state as the object path. For a private viewer outside Filament, authorize access to the record first, then generate a fresh URL:

```php
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

Gate::authorize('view', $contract);

$url = Storage::disk('media-s3')->temporaryUrl(
    $contract->document_path,
    now()->addMinutes(5),
);
```

The standard picker keeps its normal Livewire upload flow when you change the destination to S3. For a separate upload interface that sends parts directly to S3, use the Multipart setup below.

## Queue image conversions

This example stores a private original and shows a thumbnail when the worker has produced it:

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Support\Media\Images\ImageConversion;
use Bjanczak\FilamentFlexFields\Support\Media\Images\Queue\ConversionQueueOptions;

FlexImageUpload::make('cover')
    ->disk('media-s3')
    ->directory('covers')
    ->visibility('private')
    ->imageConversions([
        new ImageConversion('thumb', width: 640),
    ])
    ->previewConversion('thumb')
    ->queueImageConversions()
    ->imageConversionQueue(new ConversionQueueOptions(
        connection: 'redis',
        queue: 'media-conversions',
        timeout: 60,
    ));
```

For a web app and worker on separate hosts, point the journals at shared private storage. Add these values to your application's environment when using the standard FLEX configuration:

```dotenv
FLEX_FIELDS_MEDIA_STAGING_DISK=media-s3
FLEX_FIELDS_UPLOAD_MANIFEST_DISK=media-s3
FLEX_FIELDS_CONVERSION_JOURNAL_DISK=media-s3
```

Configure your Redis queue connection's `retry_after` above the job timeout, then start a worker:

```bash
php artisan queue:work redis --queue=media-conversions --timeout=60
```

Save a record and reopen it while the job is queued. The field keeps the original available while processing, then switches to the configured thumbnail when it is ready. Use a shared cache with atomic locks and the same application key on web and worker processes. For Spatie collections, configure conversions on the media model and use Spatie's queue settings. [Image conversion setup](/docs/file-upload-images-and-sources) · [Media OS configuration](/docs/media-os-configuration)

## Direct uploads with S3 Multipart

For large files, a custom upload interface can send parts from the browser to S3 over short-lived signed URLs. Laravel authorizes the session and issues signatures. S3 receives the bytes and reports which parts are already present.

<Note>
  Multipart is a server-side integration API. It does not replace the standard File Upload picker or register browser control routes. Use the examples below to connect a custom upload interface to your application's authorized endpoints and save flow.
</Note>

### Install the session tables

```bash
php artisan fff:uploads:install
php artisan migrate
```

The first command publishes the migration. Enable the repository in `config/filament-flex-fields.php` under `file_upload.resumable`:

```php
'resumable' => [
    'enabled' => true,
    'http' => ['enabled' => false],
],
```

The local tus endpoint is optional. Multipart uses the same session tables and your own application control routes.

### Register the service

Use an unscoped S3 disk for the Multipart service. The service writes its `prefix` directly as an object key, so leave the disk's `root` empty for this workflow. Add this binding in your application service provider's `register()` method:

```php
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\AwsSdkMultipartClient;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartPolicy;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartService;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionRepository;
use Illuminate\Support\Facades\Storage;

$this->app->bind(MultipartService::class, fn ($app) => new MultipartService(
    sessions: $app->make(UploadSessionRepository::class),
    client: new AwsSdkMultipartClient(Storage::disk('media-s3')->getClient()),
    policy: new MultipartPolicy(
        bucket: config('filesystems.disks.media-s3.bucket'),
        disk: 'media-s3',
        provider: 'aws',
        prefix: 'temporary/multipart',
        partBytes: 8 * 1024 * 1024,
        maxBytes: 512 * 1024 * 1024,
        maxParts: 1000,
        signatureSeconds: 300,
        sessionSeconds: 86400,
        batchSize: 8,
        operationSeconds: 900,
        sha256Parts: false,
    ),
));
```

| Policy setting | How to choose it |
| --- | --- |
| `bucket` and `disk` | Point both at the same bucket. Laravel reads the completed object through the named disk. |
| `provider` | `aws`, `r2` or `minio`. Set the endpoint and region on the corresponding disk. The signed endpoint must be reachable by the browser over HTTPS. |
| `prefix` | A dedicated temporary namespace. Keep permanent originals and conversions elsewhere. |
| `partBytes` | Preferred size from 5 MiB to 5 GiB. FLEX can increase it to fit `maxParts`. Only the last part can be smaller than 5 MiB. |
| `maxBytes` and `maxParts` | Application limits for the total upload and part count. FLEX caps `maxParts` at 10,000. Set lower limits appropriate to the use case. |
| `signatureSeconds` | Lifetime of a signed URL, 30–3600 seconds and capped by session expiry. Temporary AWS credentials may expire sooner. |
| `sessionSeconds` | The session lifetime. Choose at least the signature lifetime and at most seven days. |
| `batchSize` | Maximum number of parts signed per request, 1–100. Control actual upload concurrency in the browser. |
| `operationSeconds` | Time allowed before an interrupted completion or abort can be retried, 30–3600 seconds. |
| `sha256Parts` | Require a Base64 SHA-256 digest for each signed part on AWS. Keep this disabled on R2 and MinIO. |

Keep the policy stable while sessions are active. A session created under different policy values will be rejected by the new policy.

### Create, resume and complete a session

Use the [same ownership pattern as local chunks](/docs/file-upload-resumable-uploads#3-create-a-server-owned-session). Derive `$scope` from the authenticated user and the record they are allowed to edit. Save the server-owned association between the upload and the record, and rebuild that scope with a fresh policy check for each request.

Each snippet belongs in its corresponding authenticated endpoint. Validate inputs and apply your account and record quotas before starting a session:

```php
// Start. $name and $bytes come from your validated request.
$session = $multipart->start($scope, $name, $bytes);

return response()->json([
    ...$session->snapshot(),
    'partBytes' => $session->metadata['multipart']['partBytes'],
], 201);
```

```php
// Sign. Validate $numbers as a list of distinct integers first.
return response()->json(
    $multipart->signParts($scope, $sessionId, $numbers),
);
```

```php
// Resume. The browser only needs to know which part numbers S3 has.
$parts = $multipart->reconcile($scope, $sessionId);

return response()->json(array_map(
    static fn ($part): int => $part->number,
    $parts,
));
```

```php
// Complete once the browser has sent all parts.
return response()->json(
    $multipart->complete($scope, $sessionId)->snapshot(),
);
```

Send only these selected fields to the browser. Keep bucket paths, provider session metadata and completion receipts on the server. If completion times out, retry completion for the same session. FLEX can reconcile the existing object and return its completed state. The server reads authoritative part numbers and sizes from S3, so the browser never needs to submit ETags.

### Upload a signed part from the browser

Use the session's returned `partBytes`, even when it differs from your preferred size. Number parts from one. On reconnect, ask the resume endpoint which parts are already present and request fresh URLs for missing parts.

```js
async function putSignedPart(file, session, signed, signal) {
  if (file.size !== session.bytes) {
    throw new Error("The selected file size does not match the session.");
  }

  const start = (signed.number - 1) * session.partBytes;
  const part = file.slice(start, start + signed.bytes);
  if (part.size !== signed.bytes) {
    throw new Error("The selected file does not match the signed part.");
  }

  const response = await fetch(signed.url, {
    method: signed.method,
    headers: signed.headers,
    credentials: "omit",
    body: part,
    signal,
  });

  if (!response.ok) {
    throw new Error(`S3 rejected part ${signed.number} (${response.status}).`);
  }
}
```

Begin with two or three in-flight parts per file and keep a separate total limit across the page. Use the same file when resuming. Matching size alone cannot establish file identity.

If you enable `sha256Parts`, compute the digest for each exact part in a secure browser context and pass the Base64 digest to your signing endpoint. Pass the validated map as the fourth argument to `signParts()`:

```js
const bytes = await part.arrayBuffer();
const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", bytes));
const checksum = btoa(String.fromCharCode(...digest));
const checksums = { [partNumber]: checksum };
```

```php
return response()->json(
    $multipart->signParts($scope, $sessionId, $numbers, $checksums),
);
```

### Configure browser CORS

For direct part uploads from `https://admin.example.com`, add a rule like this in the S3 console. Add each real origin explicitly and allow the headers returned by your signing endpoint:

```json
[
  {
    "AllowedOrigins": ["https://admin.example.com"],
    "AllowedMethods": ["PUT"],
    "AllowedHeaders": ["content-type", "x-amz-checksum-sha256"],
    "MaxAgeSeconds": 300
  }
]
```

Allow `GET` or `HEAD` as well if your frontend reads objects through cross-origin JavaScript requests. Standard image tags and downloads have their own browser rules. CORS permits the browser request. The signature and the bucket's access policy still control access. [Amazon S3 CORS](https://docs.aws.amazon.com/AmazonS3/latest/userguide/ManageCorsUsing.html)

### Validate and save the completed object

Completion confirms that S3 assembled the expected object. Perform your final size, content and authorization checks before accepting it into the application. For example, promote a completed PDF to permanent storage using Media OS:

```php
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaPolicy;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaWrite;
use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Sources\MediaSource;
use Illuminate\Support\Facades\Storage;

$completed = $multipart->complete($scope, $sessionId);
$receipt = $completed->receipt;
$disk = Storage::disk($receipt['disk']);
$stream = $disk->readStream($receipt['path']);

if (! is_resource($stream)) {
    throw new RuntimeException('The completed upload cannot be read.');
}

try {
    $document = app(MediaOs::class)->store(
        MediaSource::stream($stream, $completed->originalName),
        new MediaWrite(
            disk: 'media-s3',
            directory: 'contracts',
            policy: new MediaPolicy(
                maxBytes: 25 * 1024 * 1024,
                mimeTypes: ['application/pdf'],
            ),
        ),
    );
} finally {
    fclose($stream);
}
```

The final policy can be stricter than the transfer policy. Persist `$document->path` on your authorized record and make acceptance idempotent using the upload session ID. Remove the temporary object only after the database records the successful acceptance. Keep a cleanup path for rejected, abandoned and rolled-back uploads. Media OS inspects the stream through the application during this step, so size your application resources for the validation and processing workload. [Media OS storage API](/docs/media-os-api) · [Save and recovery](/docs/file-upload-events-and-recovery)

## Cancel and clean up S3 uploads

| What needs cleanup | How to handle it |
| --- | --- |
| A transfer the user cancels | Call `$multipart->abort($scope, $sessionId)` from an authorized endpoint. Stop scheduling new browser PUTs first. |
| Incomplete Multipart uploads abandoned by the browser or an interrupted request | Add an S3 Lifecycle rule with `AbortIncompleteMultipartUpload` for the temporary prefix. |
| Completed objects in `temporary/multipart/` | Delete after successful acceptance, or use a separate expiry policy for that temporary prefix based on your workflow's retention window. |
| Expired Media OS staging leases and payloads | Preview with `php artisan flex-fields:prune-media-staging --dry-run`, then run the same command without `--dry-run`. |
| Expired AI edit workspaces | Run `php artisan fff:images:prune-edits --limit=100` against the configured Livewire temporary disk. |
| Cancelled conversion journals whose files have already been removed | Run `php artisan flex-fields:prune-media-conversions --days=7 --limit=1000` against the configured journal disk. |
| Capture media under explicit age-based retention | Use `php artisan flex-fields:prune-capture-media --category=uploads --dry-run`. Enable the policy only for prefixes whose contents can expire by age. |

The local `fff:uploads:prune` command handles local chunk sessions. S3 abort and lifecycle rules cover incomplete cloud transfers. Keep permanent media outside every temporary expiration prefix.

Here is a rule for the example's temporary prefix. Add it to your bucket's existing rules. Choose a duration that covers your longest permitted session:

```json
{
  "ID": "abort-incomplete-flex-uploads",
  "Filter": { "Prefix": "temporary/multipart/" },
  "Status": "Enabled",
  "AbortIncompleteMultipartUpload": { "DaysAfterInitiation": 2 }
}
```

AWS applies the rule asynchronously. Aborting incomplete Multipart uploads releases uploaded parts. Expiring already assembled objects requires a separate lifecycle action. [Amazon S3 Lifecycle](https://docs.aws.amazon.com/AmazonS3/latest/userguide/intro-lifecycle-rules.html)

## Verify your setup

1. Run the storage probe, then save and reopen a private file. A fresh signed preview should work and the same object URL without its signature should be denied.
2. For queued thumbnails, save once with the worker stopped, check the pending state, then start the worker and confirm the preview switches to the thumbnail.
3. For Multipart, upload at least two parts. Interrupt one request, reconcile the session, resume the missing parts and confirm the saved file matches the original.
4. Cancel a separate Multipart upload after its first part and verify that storage no longer lists it as active.
5. Test retention with temporary fixtures in an isolated prefix. Confirm that your active originals and variants remain accessible.

| Symptom | What to check |
| --- | --- |
| `AccessControlListNotSupported` on upload | Check **Bucket owner enforced** and the Laravel disk options above. Keep the field's visibility private. |
| `403` on a signed part | Check expiration, region, signed hostname, credentials and exact required request headers. Request a fresh signature for that part. |
| Browser reports a CORS failure | Match the exact origin, including the port, and allow every header used in the preflight. |
| Completion reports missing parts | Reconcile with the same session and send only missing parts. Use the session's part size and preserve its file identity. |
| Thumbnail remains pending after reload | Confirm the worker is running on the configured queue and can access both the original and the shared journal. |
