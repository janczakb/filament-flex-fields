---
title: "Avatar galleries"
description: "Add an optional avatar browser with local DiceBear generation, disk collections, custom providers and visible-only previews."
icon: "user"
canonical: "https://flex-fields.bjanczak.com/docs/file-upload-avatar-gallery"
---

Give people a choice between uploading a photo and picking an avatar. The full-screen gallery stacks categories vertically, with a horizontal image carousel in each category. The gallery is optional and configured independently for each field.

The gallery is for a **single avatar field**: call `avatar()` and leave `multiple()` disabled. It is not enabled on ordinary multi-file galleries. The catalogue supplies choices; the field still controls file validation, temporary upload and saving to your model.

## Enable the gallery

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;

FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarGallery()
    ->disk('public')
    ->directory('avatars')
    ->maxSize(5120);
```

This enables five FLEX collections with 96 AVIF avatars. Composer installs [FLEX Avatars](https://packagist.org/packages/useflex/avatars) with FLEX Fields. Run `php artisan filament:assets` after installing or updating to publish the local images. The gallery needs no database migration. Add DiceBear collections explicitly when you want to offer them.

[Browse the five FLEX collections](/docs/file-upload-avatar-collections) to see the artwork before choosing which collections to offer.

The user selects a tile and presses **Use avatar**. With the default upload settings, the new image replaces the current avatar in the field and starts uploading automatically. Saving the form persists the change. When inline cropping is enabled for gallery selections, the upload starts after **Save photo**. The selected SVG becomes a PNG and follows the field's normal validation, storage and conversion settings. With `instantUpload(false)`, the field queues the image instead.

Once an uploaded photo is visible, the pencil opens the avatar gallery. **Replace photo** opens the device file picker.

Use `avatarGallery(false)` to disable the gallery. `defaultAvatar()` is a separate, display-only [placeholder](/docs/file-upload-images-and-sources#static-default-avatar); choosing from the gallery creates a real uploaded file.

### Enable AI editing for an avatar

```php
FlexImageUpload::make('avatar')
    ->avatar()
    ->avatarGallery()
    ->aiImageEditor();
```

After you configure an [image editing model](/docs/file-upload-ai-image-editor), **Edit image with AI** appears for supported uploaded images. Find it under **File actions** when the avatar has more than three actions. The editor replaces the field's draft image after you accept a result. Save the form to persist the replacement.

For AVIF avatars, the server needs AVIF decoding in Imagick or GD. The editor converts the authorized input to PNG for the provider. The original avatar stays in place until you accept a result and save the form.

## Choose when to upload and save

Choosing an avatar changes the form's draft value. It does not independently save the user or another model. Keep your usual Filament create/edit form save action.

```php
FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarGallery()
    ->instantUpload(false)
    ->required()
    ->disk('public')
    ->directory('user-avatars')
    ->maxSize(2048);
```

Here the selected image waits in the field until an upload action or form submission processes it. A display-only `defaultAvatar()` does not satisfy `required()`. For a real initial saved avatar, bind the field to the existing model value as usual.

## Choose the FLEX collections

| Category key | Collection | Avatars |
| --- | --- | --- |
| `animals` | Animals | 31 |
| `art` | Art | 20 |
| `greek` | Olympus | 20 |
| `slavic` | Slavia | 12 |
| `egypt` | Nile | 13 |

The collection folders retain the artwork's original file names. Each has separate `900px` originals and `preview-300px` thumbnails. The gallery fetches thumbnails for visible tiles and reads the original after selection. Allow `image/avif` if your field restricts the accepted types explicitly.

Pass the complete list in the order you want users to see it.

```php
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarCollection;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarGallery;

FlexImageUpload::make('avatar')
    ->avatar()
    ->acceptedFileTypes(['image/avif', 'image/jpeg', 'image/png'])
    ->avatarGallery(new AvatarGallery([
        AvatarCollection::flexPack(category: 'greek'),
        AvatarCollection::flexPack(label: 'Studio artwork', category: 'art'),
    ]));
```

Choose one FLEX collection, all five, or disable the gallery for a field.

```php
// Nile alone.
$field->avatarGallery(new AvatarGallery([
    AvatarCollection::flexPack(category: 'egypt'),
]));

// All five FLEX collections, even when DiceBear is installed.
$field->avatarGallery(AvatarGallery::defaults());

// Hide the gallery and keep photo uploads available.
$field->avatarGallery(false);
```

## Set the order of avatars within a collection

Pass the avatar keys to `order` in the order you want them displayed. Each key is the filename without its extension or collection prefix. The remaining avatars keep the default FLEX Fields order. Unknown keys are skipped, so a saved order can still be used after artwork is removed.

```php
$field->avatarGallery(new AvatarGallery([
    AvatarCollection::flexPack(category: 'greek', order: ['athena', 'apollo', 'aphrodite']),
    AvatarCollection::flexPack(category: 'slavic', order: ['leshy', 'baba-yaga']),
]));
```

## Add optional DiceBear collections

Passing an `AvatarGallery` replaces the entire default collection list. FLEX does not append hidden defaults.

To generate DiceBear avatars locally, install the optional libraries. Each of the three included DiceBear styles provides 60 deterministic choices by default.

```bash
composer require dicebear/core:^10.7 dicebear/styles:^10.6
```

To show the five FLEX collections followed by Critters, Dylan and Sprouts, call `->avatarGallery(AvatarGallery::defaults(includeDiceBear: true))`. To choose individual styles or mix them with selected FLEX collections, build the list yourself.

```php
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarCollection;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarGallery;

FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarGallery(new AvatarGallery(
        collections: [
            AvatarCollection::flexPack(category: 'animals'),
            AvatarCollection::diceBear(
                style: 'critters',
                label: 'Characters',
                count: 120,
                options: ['backgroundColor' => ['b6e3f4', 'c0aede', 'd1d4f9']],
                seedPrefix: 'my-application',
            ),
            AvatarCollection::diceBear('sprouts', 'Plants', count: 36),
        ],
        tileSize: 112,
        tileRadius: 20,
        cropOnSelect: true,
    ));
```

`cropOnSelect: true` opens the inline cropper before uploading, where supported by the avatar's crop configuration. Otherwise the selected image proceeds directly to upload. `confirmSelection: false` selects immediately when a tile is clicked. DiceBear style-specific options pass to the installed DiceBear library; use options supported by that style/version.

### A smaller dialog with immediate selection

```php
FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarSize('sm')
    ->avatarGallery(new AvatarGallery(
        collections: [AvatarCollection::flexPack()],
        fullScreen: false,
        modalWidth: 900,
        tileSize: 96,
        gap: 12,
        confirmSelection: false,
        imageFit: 'contain',
    ));
```

### Show the gallery conditionally

```php
FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarGallery(fn (): AvatarGallery|bool => auth()->user()?->can('choose-brand-avatar')
        ? new AvatarGallery([AvatarCollection::flexPack()])
        : false);
```

Define `choose-brand-avatar` in your application's authorization rules. For user-specific catalogues, the provider must also check access when listing and resolving an image; the visibility of a button is not an access policy.

<Note>
Avatar artwork has its own license. Critters and Sprouts use CC0. The Dylan style remixes [Dylan! The Avatar Generator](https://www.figma.com/community/file/1356575240759683500) by Natalia Spivak under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). You can enable in-gallery credits with `showAttribution: true`. Include the required attribution when publishing avatars from a style that requires it.
</Note>

## Use your own images from a disk

No DiceBear package is needed for a disk-only gallery. Files may live on a private disk; browser requests receive previews, not private storage paths. Selecting an image copies its bytes into a new upload and leaves the catalogue original intact.

```php
FlexImageUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->avatarGallery(new AvatarGallery(
        collections: [
            AvatarCollection::disk('team', 'Our characters', 'private', [
                'pilot' => [
                    'path' => 'avatar-library/originals/pilot.png',
                    'preview' => 'avatar-library/previews/pilot.webp',
                    'label' => 'Pilot',
                ],
                'explorer' => 'avatar-library/originals/explorer.png',
            ]),
        ],
        tileRadius: 56,
        imageFit: 'contain',
    ))
    ->disk('public')
    ->directory('user-avatars');
```

Use small preview files for large catalogue originals. Preview files are read only when their tiles become visible; the original is read only after confirmation. For catalogues larger than 10,000 entries, use a paginated provider instead of passing an in-memory file map.

The source disk and upload destination are independent. In this example `private` holds the catalogue, while the chosen copy is saved to `public/user-avatars` when the form is saved. Removing a user's uploaded copy does not remove the catalogue original.

## Connect your own provider

Implement `AvatarProvider`, or adapt an existing service with `CallbackAvatarProvider`. A provider returns lightweight option metadata and resolves an allowed option to an image. Keep application authorization in **both** operations, including a fresh permission check when resolving the selected image.

```php
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarImage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarOption;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarPage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\CallbackAvatarProvider;

$provider = new CallbackAvatarProvider(
    page: function (?string $cursor, int $limit): AvatarPage {
        // Your service applies tenant and visibility rules before pagination.
        $page = app(AvatarCatalogue::class)->forUser(auth()->user())
            ->page(cursor: $cursor, limit: $limit);

        return new AvatarPage(
            items: array_map(
                fn ($avatar) => new AvatarOption($avatar->id, $avatar->name),
                $page->items,
            ),
            nextCursor: $page->nextCursor,
        );
    },
    image: function (string $id): ?AvatarImage {
        $avatar = app(AvatarCatalogue::class)->forUser(auth()->user())->find($id);

        return $avatar === null ? null : AvatarImage::disk(
            disk: $avatar->disk,
            path: $avatar->path,
            previewPath: $avatar->preview_path,
            filename: $avatar->filename,
        );
    },
);

FlexImageUpload::make('avatar')->imagesOnly()->avatar()
    ->avatarGallery(new AvatarGallery([
        new AvatarCollection('catalogue', 'Our library', $provider),
    ]));
```

`AvatarCatalogue` is your application's service, not a FLEX class. Return at most the requested number of options, use unique string IDs and an opaque next cursor, and return `null` when an image is no longer allowed. Disabled `AvatarOption`s cannot be selected.

Image adapters:

```php
// A self-contained SVG from your own generator, rasterized before upload:
AvatarImage::svg($svg, filename: 'character.svg');

// An application-controlled HTTP(S) source with a smaller preview:
AvatarImage::url($originalUrl, previewUrl: $thumbnailUrl, filename: 'character.png');

// A disk original and its optional preview:
AvatarImage::disk('private', 'original.png', previewPath: 'preview.webp');
```

URL previews are requested directly by the browser. Selected remote originals are fetched through FLEX's bounded remote fetcher and its network restrictions. If your service needs authentication, resolve an authorized disk image or generate a short-lived URL in the provider. Do not return client-supplied file paths or arbitrary remote URLs.

## Configure presentation and resource limits

All options below are named `AvatarGallery` constructor arguments. You may supply the configuration through a field callback, for example `avatarGallery(fn ($record) => app(AvatarCatalogue::class)->galleryFor($record))`.

| Option | Default | Meaning |
| --- | --- | --- |
| `collections` | Required for a custom gallery | Complete collection list; `[]` is an empty gallery |
| `pageSize` | `12` | Metadata page size, 1–48 |
| `tileSize` | `128` | Tile edge in CSS pixels, 64–240 |
| `tileRadius` | `16` | Tile corner radius, 0–120 |
| `gap` | `16` | Horizontal spacing, 0–48 |
| `fullScreen` | `true` | Use the full viewport for browsing |
| `modalWidth` | `1100` | Maximum modal width in pixels when `fullScreen` is disabled, 320–1800 |
| `imageSize` | `512` | Rasterized SVG's longest edge, 64–2048; original raster files retain their dimensions |
| `previewMaxBytes` | `524288` | Maximum bytes read per generated/disk preview, 1024–2097152 |
| `maxCachedImages` | `48` | Retained preview cache target, 12–240; visible images remain available even when the active viewport needs more |
| `maxItemsPerCollection` | `240` | Maximum accumulated metadata per row, from `pageSize` to 10000 |
| `cropOnSelect` | `false` | Offer inline cropping after selection |
| `confirmSelection` | `true` | Require **Use avatar** confirmation |
| `categoryNavigation` | `false` | Show shortcuts to category rows |
| `showAttribution` | `false` | Display collection credits |
| `imageFit` | `'cover'` | Preview fit: `cover` or `contain` |
| `buttonIcon` | `'hugeicons-image-02'` | Icon on the field's gallery button |
| `labels` | Current language | Override individual interface strings |

Label keys: `open`, `title`, `close`, `cancel`, `use`, `loading`, `empty`, `error`, `retry`, `previous`, `next`, `more`.

A gallery accepts up to 100 collections. Each collection needs a unique ID using letters, digits, `_` or `-` (up to 64 characters), a label up to 150 characters and, optionally, a description and attribution. Provider pages contain unique option IDs, at most 48 options, and an optional next cursor. The field also enforces the configured `pageSize`.

```php
new AvatarGallery(
    collections: [AvatarCollection::diceBear('sprouts')],
    labels: ['open' => 'Browse characters', 'title' => 'Choose a character'],
);
```

The modal uses the application's light/dark mode. Its explicit `.fff-avatar-gallery` classes and `--fff-gallery-bg`, `--fff-gallery-text`, `--fff-gallery-muted`, `--fff-gallery-card`, `--fff-gallery-line` and `--fff-gallery-accent` variables allow application CSS to customize its palette without styling native Filament components.

## Loading and storage

The gallery module and dialog content initialize on opening. A category requests metadata only when it becomes visible, and individual image requests respect horizontal clipping. Each tile keeps a skeleton until its image has loaded and decoded, then fades into the preview without moving surrounding tiles. Reduced motion removes the animation. Failed previews offer retry. Preview requests are batched at up to eight items and a bounded response size. Offscreen cached object URLs are released as the cache fills; closing the dialog releases its observer and previews, and late responses cannot choose an avatar after dismissal.

The FLEX Avatars JSON indexes are read on demand and cached by category in Laravel. Installing a new catalogue refreshes its cached index. The cache holds IDs and paths only.

Disk and remote raster sources must fit the byte budget and a 16-megapixel source limit. Generated SVGs must be self-contained and at most 512 KiB. A selected raster source is additionally bounded by the field's file size limit and a 16 MiB transfer ceiling; normal upload validation still runs afterward.

## Store the choice with Spatie Media Library

Use the same gallery with the optional Spatie field, on a model configured for Media Library:

```php
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;

FlexSpatieMediaLibraryFileUpload::make('avatar')
    ->imagesOnly()
    ->avatar()
    ->collection('avatars')
    ->avatarGallery(new AvatarGallery([
        AvatarCollection::flexPack(),
    ]))
    ->maxSize(2048);
```

Register `avatars` and any conversions on your Media Library model. Gallery selection is an input source: it uses that Spatie collection and its conversions, rather than introducing another media table or conversion engine. To keep one avatar in the collection, define the collection with Spatie's `singleFile()` method. See [storage and model integration](/docs/file-upload-models-and-migration) and [the complete disk-backed gallery recipe](/docs/file-upload-gallery-recipe).

## Common questions

**Can I remove DiceBear completely?** Yes. The default gallery, disk collections and custom providers that use their own image sources work without DiceBear.

**Can every field show a different catalogue?** Yes. Pass a different configuration or callback to each field. No page-wide gallery configuration is required.

**Does opening a page generate every avatar?** No. The initial configuration contains collection metadata. Category pages and visible previews are requested when the gallery opens and those parts become visible. Your provider should keep its constructor inexpensive and defer image generation to `image()`.

**Why does a choice fail to upload?** Check that its format, size and dimensions meet the field's normal rules. Also check the preview/source budgets above and that your provider still authorizes the chosen ID. The gallery does not bypass upload validation.

**Can users crop a selected image?** Set `cropOnSelect: true` for the gallery. For the full image editor and its separate Crop/Adjust dialog, see [Image editor](/docs/file-upload-image-editor).
