@php($renderedGallery = app(\Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation\UploadRenderTransport::class)->gallery(get_defined_vars()))
<div data-fff-avatar-gallery @if ($renderedGallery['id']) data-fff-control-configuration-id="{{ $renderedGallery['id'] }}" @endif>
    <template x-if="avatarGallery">
    {!! $renderedGallery['html'] !!}
    </template>
</div>
