    <div x-data="avatarGallery">
        <template x-teleport="body">
            <dialog @class(['fff-avatar-gallery', 'is-fullscreen' => $flexConfig['avatarGallery']['fullScreen']]) x-ref="galleryDialog" aria-label="{{ $flexConfig['avatarGallery']['labels']['title'] }}"
                style="--fff-gallery-width: {{ $flexConfig['avatarGallery']['modalWidth'] }}px; --fff-gallery-tile: {{ $flexConfig['avatarGallery']['tileSize'] }}px; --fff-gallery-radius: {{ $flexConfig['avatarGallery']['tileRadius'] }}px; --fff-gallery-gap: {{ $flexConfig['avatarGallery']['gap'] }}px; --fff-gallery-fit: {{ $flexConfig['avatarGallery']['imageFit'] }}"
                x-on:cancel.prevent.stop="close()" x-on:close="close()" x-on:click.stop="if ($event.target === $el) close()">
                <header class="fff-avatar-gallery__header">
                    <div class="fff-avatar-gallery__header-content fff-avatar-gallery__track">
                        <button type="button" class="fff-avatar-gallery__back" x-ref="galleryClose" x-on:click="close()" x-bind:aria-label="labels.close">
                            <x-filament::icon icon="hugeicons-arrow-left-01" />
                        </button>
                        <h2 class="fff-avatar-gallery__title" x-text="labels.title"></h2>
                    </div>
                </header>
                <div class="fff-avatar-gallery__scroll" x-ref="galleryScroll">
                    <div class="fff-avatar-gallery__categories fff-avatar-gallery__track" x-show="options.categoryNavigation && rows.length > 1" aria-label="{{ $flexConfig['avatarGallery']['labels']['title'] }}">
                        <template x-for="row in rows" :key="row.id">
                            <button type="button" class="fff-avatar-gallery__category" x-on:click="goTo(row)" x-text="row.label"></button>
                        </template>
                    </div>
                    <div class="fff-avatar-gallery__collections fff-avatar-gallery__track">
                        <p class="fff-avatar-gallery__empty" x-show="!rows.length" x-text="labels.empty"></p>
                        <template x-for="row in rows" :key="row.id">
                            <section class="fff-avatar-gallery__collection" data-gallery-kind="row" x-bind:data-collection="row.id" x-init="observe($el)">
                                <div class="fff-avatar-gallery__row-heading">
                                    <div>
                                        <h3 class="fff-avatar-gallery__row-title" x-text="row.label"></h3>
                                        <p class="fff-avatar-gallery__description" x-show="row.description" x-text="row.description"></p>
                                    </div>
                                </div>
                                <div class="fff-avatar-gallery__carousel">
                                    <div class="fff-avatar-gallery__row" data-gallery-row x-bind:data-collection="row.id" x-bind:aria-label="row.label" x-bind:aria-busy="row.loading" x-on:scroll.passive="rowScrolled(row, $el)">
                                        <template x-for="item in row.items" :key="item.id">
                                            <button type="button" class="fff-avatar-gallery__tile" data-gallery-kind="tile" x-bind:data-collection="row.id" x-bind:data-avatar="item.id" x-init="observe($el)"
                                                x-bind:aria-label="item.error ? labels.retry + ': ' + item.label : item.label" x-bind:title="item.label"
                                                x-bind:aria-busy="item.loading || (!item.ready && !item.error)" x-bind:aria-pressed="selected?.collection === row.id && selected?.id === item.id" x-bind:disabled="item.disabled || selecting"
                                                x-on:click="item.error ? retryItem(row, item) : choose(row, item)" x-on:keydown="tileKey($event)">
                                                <img class="fff-avatar-gallery__image" x-bind:class="{ 'is-ready': item.ready }" x-bind:src="item.url || null" alt="" decoding="async" referrerpolicy="no-referrer" draggable="false" x-on:load="imageLoaded(row, item, $el)" x-on:error="imageFailed(row, item, $el)" />
                                                <span class="fff-avatar-gallery__skeleton" x-bind:class="{ 'is-hidden': item.ready || item.error }" aria-hidden="true"></span>
                                                <span class="fff-avatar-gallery__retry" x-show="item.error"><x-filament::icon icon="hugeicons-refresh" /></span>
                                            </button>
                                        </template>
                                        <button type="button" class="fff-avatar-gallery__more" data-gallery-kind="more" x-bind:data-collection="row.id" x-init="observe($el)"
                                            x-show="row.nextCursor || row.loading || !row.loaded || row.error" x-bind:disabled="row.loading" x-on:click="loadRow(row)"
                                            x-bind:aria-label="row.error ? labels.retry : labels.more">
                                            <span class="fff-avatar-gallery__spinner" x-show="row.loading" aria-hidden="true"></span>
                                            <span x-text="row.error ? labels.retry : (row.loading ? labels.loading : labels.more)"></span>
                                        </button>
                                    </div>
                                    <div class="fff-avatar-gallery__arrows">
                                        <button type="button" class="fff-avatar-gallery__arrow is-previous" x-show="!row.atStart" x-on:click="scrollRow(row, -1)" x-bind:aria-label="labels.previous + ': ' + row.label"><x-filament::icon icon="hugeicons-arrow-left-01" /></button>
                                        <button type="button" class="fff-avatar-gallery__arrow is-next" x-show="!row.atEnd || row.nextCursor" x-on:click="scrollRow(row, 1)" x-bind:aria-label="labels.next + ': ' + row.label"><x-filament::icon icon="hugeicons-arrow-right-01" /></button>
                                    </div>
                                </div>
                                <p class="fff-avatar-gallery__description" x-show="row.loaded && !row.items.length && !row.error" x-text="labels.empty"></p>
                            </section>
                        </template>
                        @if ($flexConfig['avatarGallery']['showAttribution'])
                            <div class="fff-avatar-gallery__credits" x-show="rows.some(row => row.attribution)">
                                <template x-for="row in rows.filter(row => row.attribution)" :key="row.id">
                                    <p class="fff-avatar-gallery__credit">
                                        <template x-if="row.attributionUrl"><a x-bind:href="row.attributionUrl" target="_blank" rel="noopener noreferrer" x-text="row.attribution"></a></template>
                                        <template x-if="!row.attributionUrl"><span x-text="row.attribution"></span></template>
                                    </p>
                                </template>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="fff-avatar-gallery__footer" x-show="error || selecting || (options.confirmSelection && selected)" x-cloak>
                    <div class="fff-avatar-gallery__footer-content fff-avatar-gallery__track">
                        <p class="fff-avatar-gallery__status" x-bind:role="error ? 'alert' : 'status'" x-text="error || selected?.label || ''"></p>
                        <div class="fff-avatar-gallery__actions">
                            <button type="button" class="fff-avatar-gallery__button" x-on:click="close()" x-text="labels.cancel"></button>
                            <button type="button" class="fff-avatar-gallery__button is-primary" x-show="options.confirmSelection" x-bind:disabled="!selected || selecting" x-on:click="confirm()" x-bind:aria-busy="selecting">
                                <span class="fff-avatar-gallery__spinner" x-show="selecting" aria-hidden="true"></span><span x-text="labels.use"></span>
                            </button>
                        </div>
                    </div>
                </div>
            </dialog>
        </template>
    </div>
