@php
    use Filament\Support\Enums\Alignment;
    $usesImageReplacementTransport = ! $isDisabled && ($hasImageEditor || ($isAvatar && ! $isMultiple && $flexConfig['instantUpload']));
    $nativeMaxFiles = $getMaxFiles();
    $nativeMaxSize = $getMaxSize();
    $nativeMinSize = $getMinSize();
    $nativeConfig = [
        'transport' => $field->getFlexUploadTransport(),
        'uploadFailureMessage' => __('filament-flex-fields::default.file_upload.visual.failed'),
        'schemaComponentKey' => $key,
        'statePath' => $statePath,
        'initialIndex' => $initialIndex,
        'editorFailureMessage' => __('filament-flex-fields::default.file_upload.editor.failure'),
        'imageEditorMaxPixels' => min($field->getImageLimits()->sourcePixels, intdiv($field->getImageLimits()->workingBytes, 32)),
        'imageEditorMaxOutputPixels' => min($field->getImageLimits()->outputPixels, intdiv($field->getImageLimits()->workingBytes, 32)),
        'acceptedFileTypes' => $getAcceptedFileTypes(),
        'automaticallyCropImagesAspectRatio' => $automaticallyCropImagesAspectRatio,
        'automaticallyOpenImageEditorForAspectRatio' => $getAutomaticallyOpenImageEditorForAspectRatio(),
        'automaticallyResizeImagesMode' => $getAutomaticallyResizeImagesMode(),
        'automaticallyResizeImagesHeight' => $automaticallyResizeImagesHeight,
        'automaticallyResizeImagesWidth' => $automaticallyResizeImagesWidth,
        'canEditSvgs' => $canEditSvgs(),
        'confirmSvgEditingMessage' => __('filament-forms::components.file_upload.editor.svg.messages.confirmation'),
        'disabledSvgEditingMessage' => __('filament-forms::components.file_upload.editor.svg.messages.disabled'),
        'hasCircleCropper' => $hasCircleCropper,
        'hasImageEditor' => $hasImageEditor,
        'imageEditorEmptyFillColor' => $getImageEditorEmptyFillColor(),
        'imageEditorMode' => $getImageEditorMode(),
        'imageEditorViewportHeight' => $getImageEditorViewportHeight(),
        'imageEditorViewportWidth' => $getImageEditorViewportWidth(),
        'imagePreviewHeight' => $getImagePreviewHeight(),
        'isAvatar' => false,
        'isDeletable' => $isDeletable(),
        'isDisabled' => $isDisabled,
        'isDownloadable' => false,
        'isImageEditorExplicitlyEnabled' => $isImageEditorExplicitlyEnabled,
        'isMultiple' => $isMultiple,
        'isOpenable' => false,
        'isPasteable' => $isPasteable(),
        'isPreviewable' => false,
        'isReorderable' => $isReorderable(),
        'isSvgEditingConfirmed' => $isSvgEditingConfirmed(),
        'itemPanelAspectRatio' => $getItemPanelAspectRatio(),
        'loadingIndicatorPosition' => $getLoadingIndicatorPosition(),
        'locale' => app()->getLocale(),
        'maxFiles' => $nativeMaxFiles,
        'maxFilesValidationMessage' => $nativeMaxFiles ? trans_choice('validation.max.array', $nativeMaxFiles, ['attribute' => $getValidationAttribute(), 'max' => $nativeMaxFiles]) : null,
        'maxParallelUploads' => $getMaxParallelUploads(),
        'maxSize' => $nativeMaxSize ? "{$nativeMaxSize}KB" : null,
        'mimeTypeMap' => $getMimeTypeMap(),
        'minSize' => $nativeMinSize ? "{$nativeMinSize}KB" : null,
        'panelAspectRatio' => $getPanelAspectRatio(),
        'panelLayout' => $getPanelLayout(),
        'placeholder' => '',
        'removeUploadedFileButtonPosition' => $getRemoveUploadedFileButtonPosition(),
        'shouldAppendFiles' => $shouldAppendFiles(),
        'shouldAutomaticallyUpscaleImagesWhenResizing' => $shouldAutomaticallyUpscaleImagesWhenResizing(),
        'shouldOrientImageFromExif' => $shouldOrientImagesFromExif(),
        'shouldTransformImage' => (bool) ($automaticallyCropImagesAspectRatio || $automaticallyResizeImagesHeight || $automaticallyResizeImagesWidth),
        'uploadButtonPosition' => $getUploadButtonPosition(),
        'uploadingMessage' => $getUploadingMessage(),
        'uploadProgressIndicatorPosition' => $getUploadProgressIndicatorPosition(),
    ];
    $nativeRenderConfig = app(\Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation\UploadRenderTransport::class)->configuration($nativeConfig, native: true);
    $transportFingerprint = hash('sha256', json_encode(array_diff_key($nativeConfig, ['initialIndex' => true]), JSON_THROW_ON_ERROR));
@endphp
{{-- Each field selects one temporary transport; permanent persistence stays in PHP. --}}
            <div
            x-fff-load
            x-fff-load-src="{{ $usesImageReplacementTransport
                ? \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('file-upload-editor-transport', \Bjanczak\FilamentFlexFields\FilamentFlexFieldsPlugin::PACKAGE_NAME)
                : \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('file-upload-transport', \Bjanczak\FilamentFlexFields\FilamentFlexFieldsPlugin::PACKAGE_NAME) }}"
            @if (isset($nativeRenderConfig['renderConfigurationId'])) data-fff-control-configuration-id="{{ $nativeRenderConfig['renderConfigurationId'] }}" @endif
            data-fff-native-upload-config="{{ json_encode($nativeRenderConfig, JSON_THROW_ON_ERROR) }}"
            x-data="{{ $usesImageReplacementTransport ? 'fileUploadEditorTransport' : 'fileUploadTransport' }}({ ...JSON.parse($el.dataset.fffNativeUploadConfig), state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }} })"
            wire:ignore
            wire:key="{{ $livewireKey }}.upload.{{ $transportFingerprint }}"
            {{
                $attributes
                    ->merge([
                        'aria-labelledby' => "{$id}-label",
                        'id' => $id,
                        'role' => 'presentation',
                    ], escape: false)
                    ->merge($getExtraAlpineAttributes(), escape: false)
                    ->class([
                        'fff-flex-file-upload__engine',
                        'fi-fo-file-upload',
                        ($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : $alignment,
                    ])
            }}
        >
            <x-filament-flex-fields::assets
                :component="$usesImageReplacementTransport ? 'file-upload-editor-transport' : 'file-upload-transport'"
                :consumer="$livewireKey.'.transport'" :schema-component="$field"
                :capabilities="$hasImageEditor && ! $isDisabled ? ['image-editor'] : []" />
            <div class="fi-fo-file-upload-input-ctn fff-flex-file-upload__transport" aria-hidden="true" inert>
                <input
                    x-ref="input"
                    {{
                        $getExtraInputAttributeBag()
                            ->merge([
                                'aria-labelledby' => "{$id}-label",
                                'disabled' => $isDisabled,
                                'multiple' => $isMultiple,
                                'type' => 'file',
                            ], escape: false)
                    }}
                />
            </div>

            <div
                x-show="error"
                x-text="error"
                x-cloak
                aria-hidden="true"
                class="fi-fo-file-upload-error-message"
            ></div>

            @if ($hasImageEditor && (! $isDisabled))
                @include('filament-flex-fields::forms.components.partials.flex-file-upload-image-editor')
            @endif
        </div>{{-- .fff-flex-file-upload__live --}}
