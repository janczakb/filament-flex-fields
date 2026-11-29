@php
    $avatarText = 'filament-flex-fields::default.file_upload.avatar.';
    $visualText = 'filament-flex-fields::default.file_upload.visual.';
    $avatarHasPhoto = 'files[0]?.complete && !!files[0]?.preview';
    $avatarActionIcons = ['viewer' => 'hugeicons-view', 'ai-edit' => 'hugeicons-ai-image-edit'];
    $avatarActions = [];
    if (! $flexConfig['instantUpload']) {
        $avatarActions['process'] = __($visualText.'upload');
    }
    if ($field->hasFileViewer()) {
        $avatarActions['viewer'] = __('filament-flex-fields::default.file_upload.viewer.open');
    }
    $avatarActions['retry'] = __($avatarText.'retry');
    $avatarActions['discard'] = __($avatarText.'discard');
    if ($field->isPausable()) {
        $avatarActions['pause'] = __($visualText.'pause');
        $avatarActions['resume'] = __($visualText.'resume');
    } else {
        $avatarActions['cancel'] = __($visualText.'cancel');
    }
    if ($isImageEditorExplicitlyEnabled && ! $isDisabled) {
        $avatarActions['edit'] = __($visualText.'edit');
    }
    if ($flexConfig['hasAiImageEditor']) {
        $avatarActions['ai-edit'] = __('filament-flex-fields::ai-image-editor.open');
    }
    if ($isDeletable()) {
        $avatarActions['remove'] = __($visualText.'remove');
    }
    $avatarActionDisabled = static fn (string $action): string => $action === 'viewer'
        ? '!displayReady || viewerPendingId !== null'
        : 'isDisabled || !displayReady';
    $avatarGalleryDisabled = '!canAddFiles() || avatarGalleryLoading || avatarCropLoading || avatarCropBusy || avatarIsUploading()';
@endphp
<div class="fff-flex-file-upload__avatar" x-ref="avatarLayout" data-invalid="{{ __($avatarText.'invalid') }}" data-avatar-mode="rest" x-bind:data-avatar-mode="avatarCrop ? 'crop' : 'rest'" role="group" tabindex="-1" aria-label="{{ $getLabel() }}"
    x-on:keydown.escape="if (avatarCrop && !avatarCropBusy) { $event.stopPropagation(); closeAvatarCrop() }">
    <div class="fff-flex-file-upload__avatar-rest" x-bind:inert="!!avatarCrop">
        <div class="fff-flex-file-upload__avatar-shell" x-bind:class="{ 'is-dragging': isDragging, 'is-uploading': avatarIsUploading(), 'is-failed': files[0]?.failed, 'is-settling': avatarSettled !== null && avatarSettled === files[0]?.pondId }"
            x-on:dragenter="dragEnter($event)" x-on:dragleave="dragLeave($event)" x-on:dragover="dragOver($event)" x-on:drop="drop($event)">
            <button type="button" x-ref="avatarPhoto" class="fff-flex-file-upload__avatar-fallback"
                @if ($flexConfig['avatarGallery'])
                    x-on:click="{{ $avatarHasPhoto }} ? openAvatarGallery() : browse()"
                    x-bind:aria-label="{{ $avatarHasPhoto }} ? @js($flexConfig['avatarGallery']['labels']['open']) : @js(__($avatarText.'upload'))"
                @else
                    x-on:click="browse()"
                    x-bind:aria-label="files.length ? @js(__($avatarText.'replace')) : @js(__($avatarText.'upload'))"
                @endif
                disabled x-bind:disabled="!canAddFiles() || avatarGalleryLoading || avatarCropLoading || avatarCropBusy || avatarIsUploading() || !!files[0]?.failed || !!files[0]?.paused">
                @include('filament-flex-fields::forms.components.file-upload.avatar-label')
                <img class="fff-flex-file-upload__avatar-backdrop" wire:ignore
                    @if ($initialFiles[0]['preview'] ?? null) src="{{ $initialFiles[0]['preview'] }}" @else hidden @endif
                    x-bind:src="avatarPendingPreview || files[0]?.preview || null" x-bind:data-fff-viewer-file-key="files[0]?.viewerKey"
                    x-bind:hidden="!avatarPendingPreview && !files[0]?.preview" alt="" />
                @unless ($isDisabled)
                    <span class="fff-flex-file-upload__avatar-pencil" x-cloak x-show="{{ $avatarHasPhoto }} && !avatarIsUploading() && !files[0]?.failed" aria-hidden="true">
                        <x-filament::icon icon="hugeicons-edit-03" />
                    </span>
                @endunless
            </button>
            <svg class="fff-flex-file-upload__avatar-ring" x-cloak x-bind:hidden="avatarRingPhase() === 'idle'"
                x-bind:data-state="avatarRingPhase()" viewBox="0 0 100 100" aria-hidden="true">
                <circle class="fff-flex-file-upload__avatar-ring-track" cx="50" cy="50" r="48" />
                <circle class="fff-flex-file-upload__avatar-ring-value" cx="50" cy="50" r="48" pathLength="1"
                    x-bind:stroke-dasharray="avatarRingPhase() === 'settling' ? '1 1' : ((files[0]?.progressValue || (files[0]?.failed ? 22 : 0)) / 100) + ' 1'" />
            </svg>
            <svg class="fff-flex-file-upload__avatar-pulse" x-cloak x-bind:hidden="avatarRingPhase() !== 'settling'"
                x-on:animationend.self="avatarSettled = null" viewBox="0 0 100 100" aria-hidden="true">
                <circle cx="50" cy="50" r="48" />
            </svg>
        </div>
        <div class="fff-flex-file-upload__avatar-controls" x-ref="avatarRestControls">
            <div>
                @if (! $field->isLabelHidden() && ! $field->hasInlineLabel())
                    <p class="fff-flex-file-upload__avatar-title">{{ $getLabel() }} @if ($field->isMarkedAsRequired()) <span aria-hidden="true">*</span> @endif</p>
                @endif
                <div class="fff-flex-file-upload__avatar-status" role="status" aria-live="polite" aria-atomic="true">
                    <span data-active="true" x-bind:data-active="avatarMessage() === 'hint'" x-bind:aria-hidden="avatarMessage() !== 'hint'">
                        {{ $uploadRequirements->description() }}
                    </span>
                    <span data-active="false" aria-hidden="true" x-bind:data-active="avatarMessage() === 'uploading'" x-bind:aria-hidden="avatarMessage() !== 'uploading'">
                        {{ __($avatarText.'uploading') }}
                        <span aria-hidden="true" x-bind:hidden="!['progress', 'settling'].includes(avatarRingPhase())" x-text="(files[0]?.progress || 0) + '%'"></span>
                        <span class="fff-flex-file-upload__accessible-label" x-text="['progress', 'settling'].includes(avatarRingPhase()) ? Math.floor((files[0]?.progress || 0) / 25) * 25 + '%' : ''"></span>
                    </span>
                    <span class="is-success" data-active="false" aria-hidden="true" x-bind:data-active="avatarMessage() === 'updated'" x-bind:aria-hidden="avatarMessage() !== 'updated'">
                        <x-filament::icon icon="hugeicons-checkmark-circle-03" />{{ __($avatarText.'updated') }}
                    </span>
                    <span data-active="false" aria-hidden="true" x-bind:data-active="avatarMessage() === 'removed'" x-bind:aria-hidden="avatarMessage() !== 'removed'">
                        {{ __($avatarText.'removed') }}
                    </span>
                    <span class="is-error" data-active="false" aria-hidden="true" x-bind:data-active="avatarMessage() === 'error'" x-bind:aria-hidden="avatarMessage() !== 'error'">
                        <x-filament::icon icon="hugeicons-alert-circle" />
                        <span x-text="actionError || (files[0]?.failed ? @js(__($visualText.'failed')) : transportError) || @js(__($visualText.'failed'))"></span>
                    </span>
                </div>
            </div>
            <div class="fff-flex-file-upload__avatar-actions" x-bind:data-avatar-phase="avatarMessage()">
                <x-filament::button type="button" x-ref="avatarBrowse" outlined color="gray" size="sm"
                    x-show="avatarShowsAction('browse')"
                    :disabled="$isDisabled" x-on:click="browse()" x-bind:aria-disabled="!canAddFiles() || avatarCropLoading || avatarCropBusy || avatarIsUploading() || !!files[0]?.failed || !!files[0]?.paused"
                    x-bind:disabled="!canAddFiles() || avatarCropLoading || avatarCropBusy || avatarIsUploading() || !!files[0]?.failed || !!files[0]?.paused">
                    <span class="fff-flex-file-upload__avatar-action-label" x-show="!files.length" @if ($initialFiles) style="display:none" @endif>
                        <x-filament::icon icon="hugeicons-image-plus" aria-hidden="true" />{{ __($avatarText.'upload') }}
                    </span>
                    <span class="fff-flex-file-upload__avatar-action-label" x-show="files.length" @if (! $initialFiles) style="display:none" @endif>
                        <x-filament::icon icon="hugeicons-image-counter-clockwise" aria-hidden="true" />{{ __($avatarText.'replace') }}
                    </span>
                </x-filament::button>
                @if (isset($avatarActions['process']))
                    <button type="button" class="fff-flex-file-upload__avatar-button" x-show="avatarShowsAction('process')" x-cloak
                        x-on:click="fileAction(files[0], 'process')" x-bind:disabled="{{ $avatarActionDisabled('process') }}">
                        {{ $avatarActions['process'] }}
                    </button>
                @endif
                @if ($flexConfig['avatarGallery'])
                    <x-filament::button type="button" outlined color="gray" size="sm" :icon="$flexConfig['avatarGallery']['buttonIcon']"
                        x-show="avatarShowsAction('gallery')"
                        x-on:click="openAvatarGallery()" :disabled="$isDisabled"
                        x-bind:disabled="{{ $avatarGalleryDisabled }}"
                        x-bind:aria-busy="avatarGalleryLoading">
                        {{ $flexConfig['avatarGallery']['labels']['open'] }}
                    </x-filament::button>
                @endif
                @foreach ($avatarActions as $action => $label)
                    @continue($action === 'process')
                    @if ($action === 'viewer')
                        <x-filament::button type="button" outlined color="gray" size="sm"
                            :style="($initialFiles[0]['preview'] ?? false) ? null : 'display:none'"
                            x-show="avatarShowsAction('viewer')" x-cloak
                            x-on:click="fileAction(files[0], 'viewer')" x-bind:disabled="{{ $avatarActionDisabled($action) }}">
                            <span class="fff-flex-file-upload__avatar-action-label"><x-filament::icon :icon="$avatarActionIcons[$action]" aria-hidden="true" />{{ $label }}</span>
                        </x-filament::button>
                    @else
                        <button type="button" @class(['fff-flex-file-upload__avatar-button', 'is-outlined' => $action === 'cancel', 'is-primary' => $action === 'retry'])
                            x-show="avatarShowsAction(@js($action))" x-cloak
                            x-on:click="fileAction(files[0], @js($action))" x-bind:disabled="{{ $avatarActionDisabled($action) }}">
                            @if (isset($avatarActionIcons[$action]))
                                <span class="fff-flex-file-upload__avatar-action-label"><x-filament::icon :icon="$avatarActionIcons[$action]" aria-hidden="true" />{{ $label }}</span>
                            @else
                                {{ $label }}
                            @endif
                        </button>
                    @endif
                @endforeach
                @if (count($avatarActions) + ($flexConfig['avatarGallery'] ? 2 : 1) > 3)
                    <template x-if="avatarActions().length > 3">
                        <div x-data="createFileMenu()" x-id="['fff-avatar-actions']">
                            <x-filament::button type="button" outlined color="gray" size="sm" icon="hugeicons-more-horizontal" icon-size="sm"
                                x-ref="actionTrigger" x-bind:id="$id('fff-avatar-actions') + '-trigger'"
                                aria-haspopup="menu" x-bind:aria-expanded="menuExpanded" x-bind:aria-controls="$id('fff-avatar-actions')"
                                aria-label="{{ __($visualText.'more') }}"
                                x-on:click.stop="toggleMenu($event)" x-on:keydown.down.prevent.stop="toggleMenu($event)" x-on:keydown.up.prevent.stop="toggleMenu($event)" />
                            <template x-teleport="body">
                                <div x-ref="actionMenu" x-bind:id="$id('fff-avatar-actions')" role="menu" tabindex="-1"
                                    x-bind:aria-labelledby="$id('fff-avatar-actions') + '-trigger'" class="fff-upload-menu-panel"
                                    x-on:keydown="menuKeydown($event)" x-on:click.stop>
                                    <div class="fff-upload-menu-panel__items">
                                        @if ($flexConfig['avatarGallery'])
                                            <button role="menuitem" tabindex="-1" type="button" class="fff-upload-menu-panel__item"
                                                x-show="avatarShowsAction('gallery', true)" x-bind:disabled="{{ $avatarGalleryDisabled }}"
                                                x-on:click="close(); openAvatarGallery()">{{ $flexConfig['avatarGallery']['labels']['open'] }}</button>
                                        @endif
                                        @foreach ($avatarActions as $action => $label)
                                            @continue($action === 'process')
                                            <button role="menuitem" tabindex="-1" type="button"
                                                @class(['fff-upload-menu-panel__item', 'fff-upload-menu-panel__item--danger' => $action === 'remove'])
                                                x-show="avatarShowsAction(@js($action), true)" x-bind:disabled="{{ $avatarActionDisabled($action) }}"
                                                x-on:click="close(); fileAction(files[0], @js($action))">
                                                @if (isset($avatarActionIcons[$action]))
                                                    <x-filament::icon :icon="$avatarActionIcons[$action]" class="fff-upload-menu-panel__item-icon" aria-hidden="true" />
                                                @endif
                                                {{ $label }}
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            </template>
                        </div>
                    </template>
                @endif
            </div>
        </div>
    </div>
    <template x-if="avatarCropMounted">
    <div class="fff-flex-file-upload__avatar-adjust" inert x-bind:inert="!avatarCrop" wire:ignore>
        <div class="fff-flex-file-upload__avatar-stage" x-ref="avatarCropStage" tabindex="0" role="group"
            aria-label="{{ __($avatarText.'adjust') }}" aria-describedby="{{ $id }}-crop-help"
            data-invalid="{{ __($avatarText.'invalid') }}"
            x-on:pointerdown="avatarCropPointer($event, 'down')" x-on:pointermove="avatarCropPointer($event, 'move')"
            x-on:pointerup="avatarCropPointer($event, 'up')" x-on:lostpointercapture="avatarCropPointer($event, 'up')"
            x-on:pointercancel="avatarCropPointer($event, 'up')" x-on:wheel.prevent="avatarCropWheel($event)" x-on:keydown="avatarCropKey($event)">
            <div class="fff-flex-file-upload__avatar-crop-overflow" x-ref="avatarCropMatte">
                <div class="fff-flex-file-upload__avatar-crop-photo-layer" x-ref="avatarCropBackdropPhoto">
                    <img class="fff-flex-file-upload__avatar-crop-image is-muted" x-bind:src="avatarCrop?.url || null" x-bind:style="avatarCropStyle()" alt="" draggable="false" />
                </div>
            </div>
            <div class="fff-flex-file-upload__avatar-crop-circle" x-ref="avatarCropCircle">
                <img class="fff-flex-file-upload__avatar-crop-image" x-bind:src="avatarCrop?.url || null" x-bind:style="avatarCropStyle()" alt="" draggable="false" />
            </div>
        </div>
        <div class="fff-flex-file-upload__avatar-controls" x-ref="avatarCropControls">
            <div>
                <p class="fff-flex-file-upload__avatar-title">{{ __($avatarText.'adjust') }}</p>
                <p class="fff-flex-file-upload__avatar-help" id="{{ $id }}-crop-help" x-show="!actionError">{{ __($avatarText.'help') }}</p>
                <p class="fff-flex-file-upload__avatar-help" role="alert" x-show="actionError" x-text="actionError"></p>
            </div>
            <div class="fff-flex-file-upload__avatar-scale">
                <button type="button" class="fff-flex-file-upload__avatar-zoom" aria-label="{{ __($avatarText.'zoom_out') }}"
                    x-on:click="setAvatarZoom(avatarCrop.zoom - .1)" x-bind:disabled="avatarCropBusy || avatarCrop?.zoom <= 1">
                    <x-filament::icon icon="hugeicons-minus-sign" aria-hidden="true" />
                </button>
                <input type="range" class="fff-flex-file-upload__avatar-range" min="1" max="3" step="0.01" aria-label="{{ __($avatarText.'zoom') }}"
                    x-bind:value="avatarCrop?.zoom || 1" x-bind:aria-valuetext="Math.round((avatarCrop?.zoom || 1) * 100) + '%'"
                    x-bind:disabled="avatarCropBusy" x-on:input="setAvatarZoom($event.target.value)" />
                <button type="button" class="fff-flex-file-upload__avatar-zoom" aria-label="{{ __($avatarText.'zoom_in') }}"
                    x-on:click="setAvatarZoom(avatarCrop.zoom + .1)" x-bind:disabled="avatarCropBusy || avatarCrop?.zoom >= 3">
                    <x-filament::icon icon="hugeicons-add-01" aria-hidden="true" />
                </button>
            </div>
            <div class="fff-flex-file-upload__avatar-actions">
                <button type="button" class="fff-flex-file-upload__avatar-button is-primary" x-on:click="saveAvatarCrop()" x-bind:disabled="avatarCropBusy">{{ __($avatarText.'save') }}</button>
                <button type="button" class="fff-flex-file-upload__avatar-button" x-on:click="closeAvatarCrop()" x-bind:disabled="avatarCropBusy">{{ __($avatarText.'cancel') }}</button>
            </div>
        </div>
    </div>
    </template>
</div>
