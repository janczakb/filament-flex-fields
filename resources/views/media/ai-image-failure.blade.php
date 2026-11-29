<div class="fff-ai-image__failure" role="alert">
    <div class="fff-ai-image__failure-copy">
        <x-filament::icon icon="hugeicons-alert-02" />
        <h3>{{ __($editorText.'generation_failed') }}</h3>
        <p x-text="version.errorMessage"></p>
    </div>
    <div class="fff-ai-image__failure-actions">
        <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'retry') }}" title="{{ __($editorText.'retry') }}"
            x-bind:disabled="generating || applying" x-on:click="retryVersion(version)">
            <x-filament::icon icon="hugeicons-reload" />
        </button>
        <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'reuse') }}" title="{{ __($editorText.'reuse') }}"
            x-bind:disabled="applying" x-on:click="editPrompt(version.prompt, true)">
            <x-filament::icon icon="hugeicons-arrow-turn-backward" />
        </button>
        <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'delete_result') }}" title="{{ __($editorText.'delete_result') }}"
            x-bind:disabled="applying" x-on:click="deleteVersion(version)">
            <x-filament::icon icon="hugeicons-delete-02" />
        </button>
    </div>
</div>
