@php
    $editorText = 'filament-flex-fields::ai-image-editor.';
    $controls = [
        ['name' => 'model', 'options' => 'modelOptions()', 'state' => 'model', 'change' => 'values => setModel(values[0])', 'show' => 'true'],
        ['name' => 'aspect', 'options' => 'ratioOptions()', 'state' => 'aspect', 'change' => "values => { aspect = values[0] ?? 'auto' }", 'show' => 'profile?.ratios.length || profile?.preserveAspect'],
        ['name' => 'quality', 'options' => 'qualityOptions()', 'state' => 'quality', 'change' => "values => { quality = values[0] ?? 'auto' }", 'show' => 'Object.keys(profile?.qualities || {}).length'],
        ['name' => 'count', 'options' => 'countOptions()', 'state' => 'String(count)', 'change' => 'values => { count = Number(values[0] ?? 1) }', 'show' => 'profile?.counts.length > 1'],
    ];
@endphp
@foreach ($controls as $control)
    <div class="fff-flex-textarea__select" data-fff-ai-setting="{{ $control['name'] }}" x-show="{{ $control['show'] }}">
        <x-filament-flex-fields::select-control
            :label="__($editorText.$control['name'])" :options-expression="$control['options']"
            :state-expression="$control['state']" :on-change="$control['change']"
            disabled-expression="generating || applying || uploadingReference"
            :dropdown-min-width="180" :match-trigger-width="false">
            <x-slot:trigger>
                <button type="button" class="fff-flex-textarea__select-trigger" role="combobox"
                    x-ref="headlessTrigger" data-fff-open-trigger aria-haspopup="listbox"
                    aria-label="{{ __($editorText.$control['name']) }}"
                    x-bind:aria-controls="menuDomId + '-listbox'" x-bind:aria-expanded="comboboxOpen" x-bind:disabled="disabled"
                    x-bind:aria-activedescendant="headlessActiveDescendant()"
                    x-on:click="onHeadlessTriggerClick($event)" x-on:keydown="onHeadlessControlKeydown($event)">
                    <span class="fff-flex-textarea__select-value" x-text="triggerLabelHtml()"></span>
                    <x-filament::icon icon="hugeicons-arrow-down-01" class="fff-flex-textarea__select-chevron" x-bind:class="{ 'is-open': comboboxOpen }" />
                </button>
            </x-slot:trigger>
        </x-filament-flex-fields::select-control>
    </div>
@endforeach
