<?php

namespace Lambertns\MakeService;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Lambertns\MakeService\Support\ControllerInjector;

class MakeServiceCommand extends GeneratorCommand
{
    protected $name = 'make:service';
    protected $description = 'Create a new Service class and optionally inject it into a controller';
    protected $type = 'Service';

    protected $signature = 'make:service {name : The service class name}
                        {--controller= : Controller(s) to inject into (comma-separated for multiple)}
                        {--method= : (deprecated) single method name}
                        {--methods= : Comma-separated method names, e.g. "index,store,update"} 
                        {--force : Overwrite the service if it already exists}';


    public function __construct(Filesystem $files)
    {
        parent::__construct($files);
    }

    protected function getStub(): string
    {
        $custom = base_path('stubs/service.stub');
        return file_exists($custom) ? $custom : __DIR__.'/../stubs/service.stub';
    }

    protected function getDefaultNamespace($rootNamespace)
    {
        return $rootNamespace.'\\Http\\Services';
    }
    
    protected function buildControllerPath(string $controllerName): string
    {
        // Handle namespace separators (both \ and /)
        $controllerName = trim($controllerName);
        $controllerPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $controllerName);
        return app_path('Http/Controllers/' . $controllerPath . '.php');
    }

    public function handle()
    {
        $controller = $this->option('controller');
    
        // If --controller was provided, validate all controllers exist before proceeding
        if ($controller) {
            // Split by comma and clean up each controller name
            $controllers = array_filter(array_map('trim', explode(',', $controller)));
            $missingControllers = [];
            
            foreach ($controllers as $controllerName) {
                // Normalize controller path - handle namespaces properly
                $controllerPath = $this->buildControllerPath($controllerName);
                
                if (!file_exists($controllerPath)) {
                    $missingControllers[] = $controllerName;
                }
            }
            
            if (!empty($missingControllers)) {
                $this->error('The following controller(s) were not found:');
                foreach ($missingControllers as $missing) {
                    $this->error("  - {$missing}");
                }
                $this->error('Aborting service creation.');
                return self::FAILURE;
            }
        }
    
        // Prompt or parse method names before generating
        $methodsOpt = $this->option('methods');
        $single     = $this->option('method');
    
        if (!$methodsOpt && !$single && $this->input->isInteractive()) {
            $answer = $this->ask('Method names (comma-separated), or leave blank for none', '');
            if ($answer) {
                $this->input->setOption('methods', $answer);
            }
        }
    
        // Proceed with file creation
        $result = parent::handle();
    
        // Get the qualified class name for the service
        $serviceName = $this->getNameInput();
        $serviceFqn = $this->qualifyClass($serviceName);
    
        // Proceed with injection if controller was specified
        if ($controller) {
            $injector = new \Lambertns\MakeService\Support\ControllerInjector($this->files, $this->laravel['path']);
            
            // Reuse the controllers array that was validated earlier
            $controllersToInject = array_map('trim', explode(',', $controller));
            $successCount = 0;
            $failCount = 0;
            
            foreach ($controllersToInject as $controllerName) {
                if ($injector->inject($controllerName, $serviceFqn)) {
                    $this->components->info("✓ Injected into {$controllerName}");
                    $successCount++;
                } else {
                    $this->components->warn("✗ Failed to inject into {$controllerName}");
                    $failCount++;
                }
            }
            
            // Summary
            if (count($controllersToInject) > 1) {
                $this->components->info("Summary: {$successCount} successful, {$failCount} failed");
            }
        }
    
        return $result;
    }
    


    protected function replaceClass($stub, $name)
    {
        $stub = parent::replaceClass($stub, $name);

        $methodsBlock = $this->buildMethodsBlock();
        $stub = str_replace('DummyMethods', $methodsBlock, $stub);

        return $stub;
    }

    /**
     * Build the methods block from --methods or --method (deprecated).
     */
    protected function buildMethodsBlock(): string
    {
        $list = [];

        if ($opt = (string) $this->option('methods')) {
            // supports: "index, store, update"
            $list = array_filter(array_map(
                fn ($s) => trim($s),
                explode(',', $opt)
            ));
        } elseif ($single = (string) $this->option('method')) {
            $single = trim($single);
            if ($single !== '') {
                $list = [$single];
            }
        }

        if (empty($list)) {
            return '// Add your methods here';
        }

        $chunks = [];
        foreach ($list as $raw) {
            // normalize to valid method name: camelCase
            $method = \Illuminate\Support\Str::camel($raw);

            // guard against PHP keywords / invalid names (very basic)
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $method)) {
                // if invalid, skip or transform; here we skip to be safe
                $this->components->warn("Skipped invalid method name: {$raw}");
                continue;
            }

            $chunks[] = $this->renderMethod($method);
        }

        return implode("\n\n", $chunks);
    }

    protected function renderMethod(string $method): string
    {
        return <<<PHP
        /**
         *{$method}()
         */
        public function {$method}()
        {
            // TODO: implement {$method}()
        }
    PHP;
    }

}
