@php
    use Bjanczak\FilamentFlexFields\FilamentFlexFieldsPlugin;
    use Bjanczak\FilamentFlexFields\Support\FlexFieldAssets;
    use Filament\Support\Facades\FilamentAsset;
@endphp

@if (isset($annotationData['error']))
    <div class="space-y-4">
        <p role="status">{{ $annotationData['error'] }}</p>
        <x-filament::button type="button" color="gray" wire:click="unmountAction">{{ __('filament-flex-fields::image-annotations.close') }}</x-filament::button>
    </div>
@else
    <div class="fff-image-annotations" data-fff-annotations="{{ $getKey() }}" wire:ignore x-fff-load
        x-fff-load-src="{{ FilamentAsset::getAlpineComponentSrc('image-annotations', FilamentFlexFieldsPlugin::PACKAGE_NAME) }}"
        x-data="imageAnnotations(JSON.parse($el.dataset.fffAnnotationData))"
        data-fff-canvas-styles="{{ FlexFieldAssets::stylesheetHref('image-annotations') }}"
        data-fff-annotation-data="{{ json_encode([...$annotationData, 'locale' => app()->getLocale(), 'labels' => __('filament-flex-fields::image-annotations')], JSON_THROW_ON_ERROR) }}">
        <x-filament-flex-fields::assets component="image-annotations" :consumer="$getLivewireKey()" />
        <div class="fff-image-annotations__mount" x-ref="viewer"></div>
    </div>
@endif
