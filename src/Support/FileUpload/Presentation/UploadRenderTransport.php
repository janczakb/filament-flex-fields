<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation;

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;
use Bjanczak\FilamentFlexFields\Support\Rendering\ControlConfigurationDictionary;
use Bjanczak\FilamentFlexFields\Support\Rendering\ViewCustomization;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\Factory;

/** Fragment-local immutable presentation; attachment state always stays with its field. */
final class UploadRenderTransport
{
    /** @var array<string, string> */
    private array $rows = [];

    /** @var array<string, string> */
    private array $galleries = [];

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public function configuration(array $configuration, bool $native = false): array
    {
        $keys = ['schemaComponentKey', 'statePath', 'initialIndex', 'initialFiles', 'webcamModalId'];
        $local = array_intersect_key($configuration, array_flip($keys));
        $shared = array_diff_key($configuration, $local);
        $definition = app(ControlConfigurationDictionary::class)->metadata($native ? 'upload-transport' : 'upload-presentation', $shared);

        return $definition === null ? $configuration : ['renderConfigurationId' => $definition->id, ...$local];
    }

    /** @param array<string, mixed> $data
     * @return array{id: ?string, html: string}
     */
    public function row(array $data): array
    {
        $field = $data['field'];
        $safe = in_array($field::class, [FlexFileUpload::class, FlexImageUpload::class, FlexSpatieMediaLibraryFileUpload::class], true);
        foreach (['filament::components.icon', 'filament-support::components.icon'] as $iconView) {
            if (ViewCustomization::hasHooks($iconView, app('events'))) {
                $safe = false;
            }
        }
        /** @var Factory $factory */
        $factory = app('view');
        foreach (['row', 'tile', 'actions', 'tile-menu'] as $partial) {
            $view = 'filament-flex-fields::forms.components.file-upload.'.$partial;
            $expected = dirname(__DIR__, 4).'/resources/views/forms/components/file-upload/'.$partial.'.blade.php';
            if (ViewCustomization::hasHooks($view, app('events')) || realpath($factory->getFinder()->find($view)) !== realpath($expected)) {
                $safe = false;
                break;
            }
        }
        if (! $safe) {
            return ['id' => null, 'html' => view('filament-flex-fields::forms.components.file-upload.row', $data)->render()];
        }
        $shape = array_diff_key($data['flexConfig'], array_flip(['schemaComponentKey', 'statePath', 'initialFiles', 'webcamModalId', 'avatarGallery']));
        $shape['gridActions'] = $field->getGridActions();
        $shape['explicitEditor'] = $data['isImageEditorExplicitlyEnabled'];
        $key = hash('sha256', serialize([$shape, app()->getLocale(), Lang::get('filament-flex-fields::default.file_upload')]));
        $html = $this->rows[$key] ?? view('filament-flex-fields::forms.components.file-upload.row', $data)->render();
        if (count($this->rows) < 64 && strlen($html) <= 60000) {
            $this->rows[$key] = $html;
        }
        $definition = app(ControlConfigurationDictionary::class)->metadata('upload-row', ['html' => $html]);

        return ['id' => $definition?->id, 'html' => $definition === null ? $html : ''];
    }

    /** @param array<string, mixed> $data
     * @return array{id: ?string, html: string}
     */
    public function gallery(array $data): array
    {
        $field = $data['field'];
        $safe = in_array($field::class, [FlexFileUpload::class, FlexImageUpload::class, FlexSpatieMediaLibraryFileUpload::class], true);
        /** @var Factory $factory */
        $factory = app('view');
        foreach (['avatar-gallery', 'avatar-gallery-content'] as $partial) {
            $view = 'filament-flex-fields::forms.components.file-upload.'.$partial;
            $expected = dirname(__DIR__, 4).'/resources/views/forms/components/file-upload/'.$partial.'.blade.php';
            if (ViewCustomization::hasHooks($view, app('events')) || realpath($factory->getFinder()->find($view)) !== realpath($expected)) {
                $safe = false;
            }
        }
        foreach (['filament::components.icon', 'filament-support::components.icon'] as $iconView) {
            if (ViewCustomization::hasHooks($iconView, app('events'))) {
                $safe = false;
            }
        }
        $view = 'filament-flex-fields::forms.components.file-upload.avatar-gallery-content';
        if (! $safe) {
            return ['id' => null, 'html' => view($view, $data)->render()];
        }
        $key = hash('sha256', serialize([$data['flexConfig']['avatarGallery'], app()->getLocale()]));
        $html = $this->galleries[$key] ?? view($view, $data)->render();
        if (count($this->galleries) < 64 && strlen($html) <= 60000) {
            $this->galleries[$key] = $html;
        }
        $definition = app(ControlConfigurationDictionary::class)->metadata('upload-gallery', ['html' => $html]);

        return ['id' => $definition?->id, 'html' => $definition === null ? $html : ''];
    }
}
