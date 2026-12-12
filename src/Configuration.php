<?php

declare(strict_types=1);

namespace Anneal;

use Anneal\Support\Filesystem;
use InvalidArgumentException;

final readonly class Configuration
{
    public string $root;

    public function __construct(
        string $root,
        public array $sources = ['app'],
        public string $output = '.anneal',
        public array $classes = [],
        public array $passes = ['container', 'facades'],
        public ?string $bootstrap = null,
        public array $intrinsics = [],
        public ?string $configFile = null,
    ) {
        $this->root = realpath($root) ?: throw new InvalidArgumentException('Project directory does not exist.');
        foreach ([$output, ...$sources, ...($bootstrap === null ? [] : [$bootstrap]), ...($configFile === null ? [] : [$configFile])] as $path) {
            if (! is_string($path) || $path === '' || str_starts_with($path, '/')
                || preg_match('~(^|[/\\\\])\.\.([/\\\\]|$)~', $path) || str_contains($path, "\0")) {
                throw new InvalidArgumentException('Paths must be non-empty project-relative paths without parent traversal.');
            }
        }
        if ($output === '.' || in_array($output, $sources, true)) {
            throw new InvalidArgumentException('Output must be separate from source directories.');
        }
        foreach ($sources as $source) {
            if ($source === '.' || str_starts_with(trim($source, '/').'/', trim($output, '/').'/')) {
                throw new InvalidArgumentException('Output cannot contain a source directory.');
            }
        }
        foreach ($passes as $pass) {
            if (! in_array($pass, ['container', 'methods', 'controllers', 'facades', 'managers', 'eloquent', 'models', 'serializers', 'macros', 'raw', 'helpers', 'pipelines', 'events', 'jobs', 'validators', 'routes', 'resolution', 'graphs', 'config'], true)) {
                throw new InvalidArgumentException('Unknown compiler pass: '.$pass);
            }
        }
        foreach ($intrinsics as $intrinsic) {
            if (! in_array($intrinsic, ['db.raw', 'data.plain', 'data.native', 'data.scope', 'macros.static', 'release.immutable', 'framework.stock-helpers', 'graphs.stages', 'graphs.pure', 'graphs.instances', 'attributes.noop', 'http.middleware'], true)) {
                throw new InvalidArgumentException('Unknown intrinsic: '.$intrinsic);
            }
        }
        if (in_array('http.middleware', $intrinsics, true) && ! in_array('container', $passes, true)) {
            throw new InvalidArgumentException('http.middleware requires the container pass.');
        }
        if (in_array('graphs.stages', $intrinsics, true) && ! in_array('framework.stock-helpers', $intrinsics, true)) {
            throw new InvalidArgumentException('graphs.stages requires framework.stock-helpers.');
        }
        if (in_array('graphs.pure', $intrinsics, true) && ! in_array('graphs.stages', $intrinsics, true)) {
            throw new InvalidArgumentException('graphs.pure requires graphs.stages and framework.stock-helpers.');
        }
        if (in_array('graphs.instances', $intrinsics, true) && ! in_array('graphs.pure', $intrinsics, true)) {
            throw new InvalidArgumentException('graphs.instances requires graphs.pure.');
        }
        if (count(array_intersect(['data.plain', 'data.native', 'data.scope'], $intrinsics)) > 1) {
            throw new InvalidArgumentException('Choose one Data serialization contract: data.plain, data.native or data.scope.');
        }
    }

    public static function load(string $root, string $file = 'anneal.php'): self
    {
        $root = realpath($root) ?: throw new InvalidArgumentException('Project directory does not exist.');
        $path = Filesystem::within($root, $file);
        if (! is_file($path)) {
            return new self($root);
        }
        $options = require $path;
        if (! is_array($options)) {
            throw new InvalidArgumentException('Configuration must return an array.');
        }
        $allowed = ['sources', 'output', 'classes', 'passes', 'bootstrap', 'intrinsics'];
        if (array_diff(array_keys($options), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown configuration options.');
        }

        return new self(...['root' => $root, ...$options, 'configFile' => $file]);
    }
}
