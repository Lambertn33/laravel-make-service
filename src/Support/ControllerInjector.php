<?php

namespace Lambertns\MakeService\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

class ControllerInjector
{
    public function __construct(
        protected Filesystem $files,
        protected string $appPath
    ) {}

    public function inject(string $controllerName, string $serviceFqn): bool
    {
        // Normalize controller path from short or FQCN, tolerate slashes
        $controllerName = ltrim($controllerName, '\\/');
        $controllerName = str_replace('/', '\\', $controllerName);

        $controllerPath = $this->pathFromControllerClass($controllerName);
        
        if (!$controllerPath || !$this->files->exists($controllerPath)) {
            return false;
        }

        $content = $this->files->get($controllerPath);

        // Ensure import
        $content = $this->ensureUseStatement($content, $serviceFqn);

        // Find class name
        if (!preg_match('/^\s*class\s+(\w+)/m', $content, $m)) {
            // Could be abstract/final; try broader
            if (!preg_match('/^\s*(?:final|abstract)\s+class\s+(\w+)/m', $content, $m)) {
                return false;
            }
        }
        $className = $m[1];

        // Constructor injection with property promotion (PHP 8+)
        $serviceShort = class_basename($serviceFqn);
        $prop = Str::camel($serviceShort);

        if (preg_match('/function\s+__construct\s*\(/', $content)) {
            $content = $this->injectIntoExistingConstructor($content, $serviceShort, $prop);
        } else {
            // Create new constructor with property promotion
            $constructor = "    public function __construct(\n        private {$serviceShort} \${$prop}\n    )\n    {\n    }";
            
            // Find class opening brace and insert constructor after it
            $pattern = '/(class\s+'.$className.'[^{]*\{)\s*/';
            $replacement = "$1\n{$constructor}\n";
            
            $content = preg_replace($pattern, $replacement, $content, 1) ?? $content;
        }

        $this->files->put($controllerPath, $content);
        return true;
    }

    protected function pathFromControllerClass(string $controllerClass): ?string
    {
        // Accept FQCN or short class under App\Http\Controllers
        $controllerClass = preg_replace('/^App\\\\Http\\\\Controllers\\\\/i', '', $controllerClass);
        $file = str_replace('\\', DIRECTORY_SEPARATOR, $controllerClass).'.php';
        return $this->appPath.DIRECTORY_SEPARATOR.'Http'.DIRECTORY_SEPARATOR.'Controllers'.DIRECTORY_SEPARATOR.$file;
    }

    /**
     * Insert a `use <FQN>;` in the correct place:
     * - after the namespace
     * - after any contiguous top-level use statements
     * - before the class definition
     */
    protected function ensureUseStatement(string $content, string $serviceFqn): string
    {
        // If already imported, we're done
        $useExact = 'use '.$serviceFqn.';';
        
        // Check if the use statement already exists
        if (preg_match('/^\s*use\s+'.preg_quote($serviceFqn, '/').'\s*;/mi', $content)) {
            return $content;
        }

        // Split content into lines
        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split("/\r\n|\n|\r/", $content);
        
        $namespaceIndex = -1;
        $insertIndex = -1;
        
        // Find namespace and determine insertion point
        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];
            
            // Find namespace declaration
            if (preg_match('/^\s*namespace\s+[^;]+;/', $line)) {
                $namespaceIndex = $i;
            }
            
            // Find class declaration - insert before this
            if (preg_match('/^\s*(?:final\s+|abstract\s+)?class\s+\w+/', $line)) {
                $insertIndex = $i;
                break;
            }
        }
        
        // If we found both namespace and class
        if ($namespaceIndex >= 0 && $insertIndex >= 0) {
            // Check for existing use statements between namespace and class
            $useIndex = -1;
            for ($i = $namespaceIndex + 1; $i < $insertIndex; $i++) {
                if (preg_match('/^\s*use\s+[^;]+;/', $lines[$i])) {
                    $useIndex = $i;
                }
            }
            
            // Insert after last use statement, or after namespace  
            $targetIndex = $useIndex >= 0 ? $useIndex + 1 : $namespaceIndex + 1;
            
            // Check if there's already a blank line after the insertion point
            $hasBlankLine = isset($lines[$targetIndex]) && trim($lines[$targetIndex]) === '';
            
            array_splice($lines, $targetIndex, 0, [$useExact]);
            
            // Add a blank line for spacing if there wasn't one
            if (!$hasBlankLine && isset($lines[$targetIndex + 1]) && trim($lines[$targetIndex + 1]) !== '') {
                array_splice($lines, $targetIndex + 1, 0, ['']);
            }
            
            return implode($eol, $lines);
        }
        
        return $content;
    }

    protected function injectIntoExistingConstructor(string $content, string $serviceShort, string $prop): string
    {
        // Add typed parameter with property promotion if missing
        if (!preg_match('/__construct\s*\(([^)]*)\)/', $content, $m)) {
            return $content;
        }

        $params = $m[1];
        // Check if parameter already exists (with or without property promotion)
        if (!preg_match('/\b'.preg_quote($serviceShort, '/').'\s+(?:private|protected|public\s+)?\$'.preg_quote($prop, '/').'\b/', $params)) {
            // Add parameter with property promotion
            $newParam = "private {$serviceShort} \${$prop}";
            
            // Clean up any extra blank lines before adding parameter
            $params = preg_replace('/\s+$/', '', $params); // Remove trailing whitespace
            $newParams = trim($params) === ''
                ? $newParam
                : $params.",\n        {$newParam}";

            $content = preg_replace(
                '/(__construct\s*\()([^)]*)(\))/',
                "$1{$newParams}$3",
                $content,
                1
            ) ?? $content;
        }

        return $content;
    }
}
