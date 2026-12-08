<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

class ModuleBoundaryTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function boundaries(): array
    {
        return [
            'Portfolio does not import Tenancy' => ['Portfolio', ['App\\Modules\\Tenancy']],
            'Identity does not import Portfolio or Tenancy' => ['Identity', ['App\\Modules\\Portfolio', 'App\\Modules\\Tenancy']],
        ];
    }

    /**
     * @param  list<string>  $forbidden
     */
    #[DataProvider('boundaries')]
    public function test_module_does_not_import_forbidden_modules(string $module, array $forbidden): void
    {
        $offenders = collect(File::allFiles(app_path("Modules/{$module}")))
            ->filter(function (SplFileInfo $file) use ($forbidden): bool {
                $source = $file->getContents();

                foreach ($forbidden as $namespace) {
                    if (str_contains($source, $namespace)) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (SplFileInfo $file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $offenders);
    }
}
