@php $editorText = 'filament-flex-fields::ai-image-editor.'; @endphp
<input type="file" data-fff-image-reference-input class="fff-ai-image__sr-only" accept="image/jpeg,image/png,image/webp" multiple tabindex="-1" aria-hidden="true" aria-label="{{ __($editorText.'references') }}" x-on:change="addReferences($el.files)" />
                        <div class="fff-ai-image__references" x-show="referenceRows.length || uploadingReference">
                            <template x-for="reference in referenceRows" x-bind:key="reference.filename">
                                <div class="fff-ai-image__reference">
                                    <img x-bind:src="reference.url" x-bind:alt="reference.name" />
                                    <button type="button" class="fff-ai-image__icon" x-bind:disabled="generating || applying || uploadingReference"
                                        x-bind:aria-label="@js(__($editorText.'remove_reference')) + ': ' + reference.name" x-on:click="removeReference(reference.filename)">
                                        <x-filament::icon icon="hugeicons-cancel-01" />
                                    </button>
                                </div>
                            </template>
                            <span x-show="uploadingReference" role="status">{{ __($editorText.'uploading_reference') }}</span>
                        </div>
