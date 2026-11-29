@if ($isAvatar)
    @include('filament-flex-fields::forms.components.file-upload.avatar')
@else
    <div @class(['fff-flex-file-upload__source-card fff-flex-file-upload__dropzone', 'fff-flex-file-upload__dropzone--compact' => $field->shouldUseCompactHeader()]) x-bind:class="{ 'is-dragging': isDragging, 'is-pressed': outlineActive, 'is-full': !canAddFiles() }"
        x-on:click.capture="pulseOutline()" role="group" aria-label="{{ $field->getDropzoneLabel() ?? __('filament-flex-fields::default.file_upload.visual.heading') }}"
        aria-disabled="{{ ($isDisabled || $field->isUploadAtCapacity()) ? 'true' : 'false' }}" x-bind:aria-disabled="!canAddFiles()"
        tabindex="{{ ($isDisabled || $field->isUploadAtCapacity()) ? -1 : 0 }}" x-bind:tabindex="@js($field->isFileUploadSourceEnabled()) && canAddFiles() ? 0 : -1"
        x-on:click="if (@js($field->isFileUploadSourceEnabled()) && canAddFiles() && !$event.target.closest('button, a, input')) { $event.currentTarget.focus({ preventScroll: true }); browse() }"
        x-on:keydown.enter.self.prevent="if (@js($field->isFileUploadSourceEnabled())) browse()" x-on:keydown.space.self.prevent="if (@js($field->isFileUploadSourceEnabled())) browse()"
        x-on:dragenter="if (@js($field->isFileUploadSourceEnabled())) dragEnter($event)" x-on:dragleave="dragLeave($event)" x-on:dragover="if (@js($field->isFileUploadSourceEnabled())) dragOver($event)" x-on:drop="if (@js($field->isFileUploadSourceEnabled())) drop($event)">
        @include('filament-flex-fields::forms.components.file-upload.frame')
        @include('filament-flex-fields::forms.components.file-upload.source-header', [
            'source' => 'file',
            'heading' => $field->getDropzoneLabel() ?? __('filament-flex-fields::default.file_upload.visual.heading'),
            'description' => $field->getEmptyStateHint() ?? __('filament-flex-fields::default.file_upload.visual.hint'),
        ])
        <div class="fff-flex-file-upload__source-controls" @if ($field->getUploadSourceActions() !== []) style="gap:8px;flex-wrap:wrap" @endif>
            @if ($field->isFileUploadSourceEnabled())
            <button type="button" class="fff-flex-file-upload__select" wire:ignore.self disabled
                @if (! $isDisabled && ! $field->isUploadAtCapacity()) data-fff-upload-initializing @endif
                x-bind:data-fff-upload-initializing="null"
                x-on:click="browse()" x-bind:disabled="!canAddFiles()">
                {{ $field->getFileUploadSourceLabel() }}
            </button>
            @endif
            @foreach ($field->getUploadSourceActions() as $sourceAction)
                {{ $sourceAction }}
            @endforeach
        </div>
    </div>
@endif
