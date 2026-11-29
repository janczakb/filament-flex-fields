@php
    use Bjanczak\FilamentFlexFields\FilamentFlexFieldsPlugin;
    use Filament\Support\Facades\FilamentAsset;

    $editorText = 'filament-flex-fields::ai-image-editor.';
    $imageConfiguration = [
        'source' => $imageSource,
        'models' => $imageModels,
        'canAccept' => $imageCanAccept,
        'workspace' => $imageWorkspace,
        'discardUrl' => route('filament-flex-fields.media.ai-image-edits.discard'),
        'csrfToken' => csrf_token(),
        'labels' => [
            'generating' => __($editorText.'generating'),
            'failed' => __($editorText.'failed'),
            'applyFailed' => __($editorText.'apply_failed'),
            'modelDefault' => __($editorText.'model_default'),
            'originalAspect' => __($editorText.'original_aspect'),
            'referenceLimit' => __($editorText.'reference_limit'),
            'referenceFailed' => __($editorText.'reference_failed'),
            'referenceExpired' => __($editorText.'reference_expired'),
            'generationFailed' => __($editorText.'generation_failed'),
            'references' => __($editorText.'references'),
            'referenceTotal' => __($editorText.'reference_total'),
            'queued' => __($editorText.'queued'),
            'uncertain' => __($editorText.'uncertain'),
        ],
    ];
@endphp
<div class="fff-ai-image" data-fff-image-workspace="{{ $getKey() }}" x-fff-load
    x-on:keydown.escape.window="if (isTopmost() && !$event.defaultPrevented) closeWorkspace()"
    x-fff-load-src="{{ FilamentAsset::getAlpineComponentSrc('ai-image-editor', FilamentFlexFieldsPlugin::PACKAGE_NAME) }}"
    data-fff-image-config="{{ json_encode($imageConfiguration, JSON_THROW_ON_ERROR) }}"
    x-data="aiImageEditor(JSON.parse($el.dataset.fffImageConfig))" wire:ignore
    data-fff-image-reference-state="{{ $getChildSchema()->getStatePath() }}.imageReferences">
    <x-filament-flex-fields::assets component="ai-image-editor" :consumer="$getLivewireKey()" />
    <div class="fff-ai-image__header">
        <div class="fff-ai-image__title">
            <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'back') }}" x-bind:disabled="applying" x-on:click="closeWorkspace()">
                <x-filament::icon icon="hugeicons-arrow-left-01" />
            </button>
            <h2>{{ $imageSource['name'] ?? __($editorText.'open') }}</h2>
        </div>
        <div class="fff-ai-image__strip" aria-label="{{ __($editorText.'history') }}">
            <template x-for="version in previewVersions.toReversed()" x-bind:key="version.id">
                <button type="button" class="fff-ai-image__thumb" x-bind:aria-label="version.name"
                    x-bind:aria-pressed="selected === version.id" x-bind:disabled="applying" x-on:click="selected = version.id">
                    <span class="fff-ai-image__shimmer" x-show="version.pending" aria-hidden="true"></span>
                    <span class="fff-ai-image__failure-mark" x-show="version.failed" aria-hidden="true"><x-filament::icon icon="hugeicons-alert-02" /></span>
                    <img x-show="version.url" x-bind:src="version.url" alt="" decoding="async" />
                </button>
            </template>
        </div>
        <div class="fff-ai-image__controls">
            <button type="button" class="fff-ai-image__history-toggle" aria-label="{{ __($editorText.'history') }}"
                x-bind:aria-expanded="showHistory" x-on:click="showHistory = !showHistory">
                <x-filament::icon icon="hugeicons-time-quarter-pass" />
                <span x-text="showHistory ? @js(__($editorText.'hide_history')) : @js(__($editorText.'show_history'))"></span>
            </button>
            <button type="button" class="fff-ai-image__history-toggle" x-show="canAccept && history.length" x-bind:disabled="applying" x-on:click="closeWorkspace()">{{ __($editorText.'discard') }}</button>
            <template x-if="canAccept && currentImage?.token">
                <button type="button" class="fff-ai-image__done" x-bind:disabled="applying || generating"
                    x-on:click="acceptEdit()" x-text="applying ? @js(__($editorText.'applying')) : @js(__($editorText.'apply'))"></button>
            </template>
            <button type="button" class="fff-ai-image__done" x-show="(!canAccept || !currentImage?.token) && !(canAccept && history.length)" x-bind:disabled="applying" x-on:click="closeWorkspace()">{{ __($editorText.'done') }}</button>
        </div>
    </div>

    @if ($imageSource)
        <div class="fff-ai-image__body" x-bind:class="{ 'has-history': showHistory || !!error }">
            <div class="fff-ai-image__workspace">
                <div class="fff-ai-image__stage" x-bind:aria-busy="!!currentImage?.pending">
                    <div class="fff-ai-image__frame" x-bind:style="{ '--fff-ai-ratio': currentImage?.ratio ?? 1 }">
                        <template x-if="currentImage?.url">
                            <img class="fff-ai-image__photo" x-bind:src="currentImage.url" x-bind:alt="currentImage.name"
                                x-bind:class="{ 'is-result': currentImage.id !== 'original' }" decoding="async" x-on:load="setRatio($el)" />
                        </template>
                        <template x-if="currentImage?.pending">
                            <div class="fff-ai-image__shimmer" aria-hidden="true"></div>
                        </template>
                    </div>
                    <span class="fff-ai-image__sr-only" role="status" x-text="generating ? currentImage?.name : ''"></span>
                </div>

                @if ($imageEditEnabled)
                    <div class="fff-ai-image__composer" x-bind:data-generating="generating">
                        {{ $getChildSchema() }}
                        <p class="fff-ai-image__footnote" x-show="canAccept && currentImage?.token">{{ __($editorText.'save_hint') }}</p>
                    </div>
                @endif
            </div>

            <aside class="fff-ai-image__history" x-bind:class="{ 'has-message': !!error }" x-show="showHistory || !!error" aria-label="{{ __($editorText.'history') }}">
                <div class="fff-ai-image__error" x-show="error" role="alert">
                    <x-filament::icon icon="hugeicons-alert-02" />
                    <p x-text="error"></p>
                    <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'dismiss') }}" x-on:click="error = ''">
                        <x-filament::icon icon="hugeicons-cancel-01" />
                    </button>
                </div>
                <div class="fff-ai-image__history-source">
                    <button class="fff-ai-image__card" type="button" x-bind:aria-pressed="selected === 'original'" x-on:click="selected = 'original'">
                        <img src="{{ $imageSource['url'] }}" alt="{{ __($editorText.'original') }}" decoding="async" />
                    </button>
                    <p>{{ __($editorText.'original') }}</p>
                </div>
                <template x-for="version in history" x-bind:key="version.id">
                    <article class="fff-ai-image__history-entry">
                        <template x-if="version.failed">
                            @include('filament-flex-fields::media.ai-image-failure')
                        </template>
                        <template x-if="!version.failed">
                            <button type="button" class="fff-ai-image__card" x-bind:aria-label="version.name"
                                x-bind:aria-pressed="selected === version.id" x-bind:disabled="applying" x-on:click="selected = version.id">
                                <span class="fff-ai-image__shimmer" x-show="version.pending" aria-hidden="true"></span>
                                <template x-if="version.url"><img x-bind:src="version.url" alt="" decoding="async" /></template>
                            </button>
                        </template>
                        <img class="fff-ai-image__source-chip" x-bind:src="version.baseImage?.url || @js($imageSource['url'])" alt="{{ __($editorText.'original') }}" loading="lazy" decoding="async" />
                        <div class="fff-ai-image__history-prompt">
                            <p x-text="version.prompt"></p>
                            <button type="button" class="fff-ai-image__icon" aria-label="{{ __($editorText.'reuse') }}" x-on:click="editPrompt(version.prompt, true)">
                                <x-filament::icon icon="hugeicons-arrow-turn-backward" />
                            </button>
                        </div>
                    </article>
                </template>
            </aside>
        </div>
    @else
        <p class="fff-ai-image__empty" role="status">{{ __($editorText.'unavailable') }}</p>
    @endif

</div>
