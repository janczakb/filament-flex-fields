{{-- Same row template for SSR and browser state, with matched dimensions. --}}
<div class="fff-flex-file-upload__files" x-show="!presentationMounted && files.length" @if (! $initialFiles) style="display: none;" @endif>
    @foreach ($initialFiles as $file)
        @include('filament-flex-fields::forms.components.file-upload.row', [
            'client' => false,
            'storedSecondaryActions' => $presentation->storedSecondaryActionCount($file, $runtimeConfig),
        ])
    @endforeach
</div>
{{-- The mounted owner updates these rows from the owned transfer collection; server morphs must not re-cloak them. --}}
@php($renderedRow = app(\Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation\UploadRenderTransport::class)->row([...get_defined_vars(), 'client' => true]))
<div class="fff-flex-file-upload__files" data-fff-upload-row @if ($renderedRow['id']) data-fff-control-configuration-id="{{ $renderedRow['id'] }}" @endif wire:ignore x-show="presentationMounted && files.length" x-cloak>
    <template x-for="file in files" :key="file.id">
        {!! $renderedRow['html'] !!}
    </template>
</div>
