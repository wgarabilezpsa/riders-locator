<?php

namespace Riders\AndroidLocation;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\File;
use Native\Mobile\Plugins\Commands\NativePluginHookCommand;

class PrepareGuidanceBuild extends NativePluginHookCommand
{
    private const ANDROID = 'http://schemas.android.com/apk/res/android';

    private const TOOLS = 'http://schemas.android.com/tools';

    protected $signature = 'riders:prepare-android-guidance';

    public function handle(): int
    {
        if (! $this->isAndroid()) {
            return self::SUCCESS;
        }

        $key = trim((string) config('prototype.google_navigation_key'));

        if ($key !== '' && ! preg_match('/\A[A-Za-z0-9_-]+\z/', $key)) {
            $this->error('The Google Navigation SDK key contains invalid characters.');

            return self::FAILURE;
        }

        $this->configureGradle();
        $this->removeBridgePayloadLogs();
        $this->configureManifest($key);

        return self::SUCCESS;
    }

    private function configureGradle(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // A copied NativePHP project can reuse Gradle configuration with paths to the old checkout.
            $properties = $this->buildPath().'/gradle.properties';
            $settings = preg_replace('/^[ \t]*org\.gradle\.configuration-cache[ \t]*=[^\r\n]*/m', 'org.gradle.configuration-cache=false', File::get($properties), count: $cacheSettings);
            File::put($properties, $cacheSettings > 0 ? $settings : rtrim($settings, "\r\n")."\norg.gradle.configuration-cache=false\n");
        }

        $catalog = $this->buildPath().'/gradle/libs.versions.toml';
        // Both navigation SDKs publish Kotlin 2.3 metadata.
        $versions = preg_replace_callback('/^kotlin = "([^"\r\n]+)"$/m', static function (array $match): string {
            return version_compare($match[1], '2.3.20', '<') ? 'kotlin = "2.3.20"' : $match[0];
        }, File::get($catalog), count: $versionsFound);

        if ($versionsFound !== 1) {
            throw new \RuntimeException('The Android Gradle catalog is missing its Kotlin version.');
        }

        File::put($catalog, $versions);

        $gradle = $this->buildPath().'/app/build.gradle.kts';
        $script = File::get($gradle);
        if (! str_contains($script, 'isCoreLibraryDesugaringEnabled = true')) {
            $script = str_replace('    compileOptions {', "    compileOptions {\n        isCoreLibraryDesugaringEnabled = true", $script);
        }

        $script = preg_replace('/^    kotlinOptions \{\R.*?^    \}\R\R?/ms', '', $script, count: $oldOptions);

        if ($oldOptions === 1) {
            $script .= <<<'GRADLE'

                kotlin {
                    compilerOptions {
                        jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17)
                        freeCompilerArgs.add("-Xsuppress-version-warnings")
                    }
                }

                GRADLE;
        }

        File::put($gradle, $script);
    }

    private function removeBridgePayloadLogs(): void
    {
        // NativePHP 4.9 traces raw bridge payloads in debug builds, including sharing credentials.
        $path = $this->buildPath().'/app/src/main/cpp/bridge_jni.cpp';
        $source = File::get($path);
        $sourceWithoutPayloadLogs = preg_replace([
            '/^[ \t]*if \(parametersJSON\) \{\R'
                .'[ \t]*LOGT\("[^"\r\n]*Parameters JSON: %s", parametersJSON\);\R'
                .'[ \t]*\} else \{\R'
                .'[ \t]*LOGT\("[^"\r\n]*Parameters JSON: NULL"\);\R'
                .'[ \t]*\}\R/m',
            '/^[ \t]*LOGT\("[^"\r\n]*Result JSON: %s", resultStr\);\R\R?/m',
        ], '', $source);

        if ($sourceWithoutPayloadLogs === null || preg_match('/\bLOG[A-Z]*\("[^"\r\n]*(?:Parameters|Result) JSON:/', $sourceWithoutPayloadLogs)) {
            throw new \RuntimeException('Could not remove NativePHP Android bridge payload logging.');
        }

        if ($sourceWithoutPayloadLogs !== $source) {
            File::put($path, $sourceWithoutPayloadLogs);
        }
    }

    private function configureManifest(#[\SensitiveParameter] string $key): void
    {
        $path = $this->buildPath().'/app/src/main/AndroidManifest.xml';
        $document = new DOMDocument;
        $document->load($path, LIBXML_NONET);
        $manifest = $document->documentElement;
        $application = $manifest->getElementsByTagName('application')->item(0);
        $this->installRideIcon($application);

        $backgroundPermission = $this->findOrCreate($manifest, 'uses-permission', 'android.permission.ACCESS_BACKGROUND_LOCATION');
        $backgroundPermission->setAttributeNS(self::TOOLS, 'tools:node', 'remove');

        $googleKey = $this->findOrCreate($application, 'meta-data', 'com.google.android.geo.API_KEY');
        $googleKey->setAttributeNS(self::ANDROID, 'android:value', $key);

        $navigationService = $this->findOrCreate($application, 'service', 'com.stadiamaps.ferrostar.core.service.FerrostarForegroundService');
        $navigationService->setAttributeNS(self::ANDROID, 'android:stopWithTask', 'true');

        $this->declareSpeechQuery($manifest);

        // NativePHP can add an identical permission when a previous XML write changed tag spacing.
        $seen = [];
        foreach (iterator_to_array($manifest->getElementsByTagName('uses-permission')) as $permission) {
            $definition = $permission->C14N();
            if (isset($seen[$definition])) {
                $manifest->removeChild($permission);
            }
            $seen[$definition] = true;
        }

        $document->save($path);
    }

    private function installRideIcon(DOMElement $application): void
    {
        $artwork = public_path('images/riders-locator.png');
        if (! File::isFile($artwork)) {
            return;
        }

        $resources = $this->buildPath().'/app/src/main/res';
        File::ensureDirectoryExists($resources.'/drawable-nodpi');
        File::ensureDirectoryExists($resources.'/mipmap-anydpi-v26');
        File::ensureDirectoryExists($resources.'/values');
        File::copy($artwork, $resources.'/drawable-nodpi/riders_launcher_art.png');
        File::put($resources.'/values/riders_launcher_colors.xml', <<<'XML'
            <resources>
                <color name="riders_launcher_background">#102820</color>
            </resources>
            XML);
        File::put($resources.'/mipmap-anydpi-v26/riders_launcher.xml', <<<'XML'
            <adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
                <background android:drawable="@color/riders_launcher_background" />
                <foreground android:drawable="@drawable/riders_launcher_art" />
            </adaptive-icon>
            XML);

        $application->setAttributeNS(self::ANDROID, 'android:icon', '@mipmap/riders_launcher');
        $application->setAttributeNS(self::ANDROID, 'android:roundIcon', '@mipmap/riders_launcher');
    }

    private function declareSpeechQuery(DOMElement $manifest): void
    {
        $document = $manifest->ownerDocument;
        $queries = $manifest->getElementsByTagName('queries')->item(0) ?? $manifest->appendChild($document->createElement('queries'));
        foreach ($queries->getElementsByTagName('action') as $action) {
            if ($action->getAttributeNS(self::ANDROID, 'name') === 'android.intent.action.TTS_SERVICE') {
                return;
            }
        }

        $speechIntent = $queries->appendChild($document->createElement('intent'));
        $this->findOrCreate($speechIntent, 'action', 'android.intent.action.TTS_SERVICE');
    }

    private function findOrCreate(DOMElement $parent, string $tag, string $name): DOMElement
    {
        foreach ($parent->getElementsByTagName($tag) as $element) {
            if ($element->getAttributeNS(self::ANDROID, 'name') === $name) {
                return $element;
            }
        }

        $element = $parent->ownerDocument->createElement($tag);
        $element->setAttributeNS(self::ANDROID, 'android:name', $name);
        $parent->appendChild($element);

        return $element;
    }
}
