<?php

namespace AjCastro\ScribeTdd\TestResults;

use AjCastro\ScribeTdd\Tests\ExampleCreator;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use Knuckles\Scribe\Extracting\RouteDocBlocker;
use Mpociot\Reflection\DocBlock;

class RouteTestResult
{
    protected static $cache = [];

    public static function getTestResultForRoute(Route $route)
    {
        $dir = ExampleCreator::writeDir($route);
        if ($result = static::$cache[$dir] ?? null) {
            return $result;
        }

        if (File::missing($dir)) {
            return [];
        }

        return static::$cache[$dir] = static::loadTestResults($dir);
    }

    public static function loadTestResults($dir)
    {
        $result = [
            'test_class' => '',
            'test_class_docblock' => null,
            'test_method' => '',
            'test_method_docblock' => null,
            'url_params' => [],
            'query_params' => [],
            'body_params' => [],
            'responses' => [],
        ];

        $files = File::files($dir);
        $responseIndexByStatusCode = [];

        foreach ($files as $file) {
            $array = static::decodeFile($file->getPathname());

            $result['test_class'] = $array['test_class'] ?? $result['test_class'];
            $result['test_class_docblock'] = $array['test_class_docblock'] ?? $result['test_class_docblock'];
            $result['test_method'] = $array['test_method'] ?? $result['test_method'];
            $result['test_method_docblock'] = $array['test_method_docblock'] ?? $result['test_method_docblock'];

            $result['url_params'] = $result['url_params'] + ($array['url_params'] ?? []);
            $result['query_params'] = $result['query_params'] + ($array['query_params'] ?? []);
            $result['body_params'] = $result['body_params'] + ($array['body_params'] ?? []);

            foreach ($array['responses'] ?? [] as $response) {
                $statusCode = $response['status'] ?? null;
                if (!isset($responseIndexByStatusCode[$statusCode])) {
                    $responseIndexByStatusCode[$statusCode] = count($result['responses']);
                    $result['responses'][] = $response;

                    continue;
                }

                // Scribe allows one response per status code, so the first one stays as the example. The keys that
                // only the following ones bring (e.g. fields that only an admin receives) are added to it, so the
                // schema does not depend on which recording comes first in alphabetical order.
                $index = $responseIndexByStatusCode[$statusCode];
                $result['responses'][$index]['content'] = static::mergeResponseContents(
                    $result['responses'][$index]['content'] ?? null,
                    $response['content'] ?? null
                );
            }
        }

        return $result;
    }

    protected static function mergeResponseContents(?string $content, ?string $otherContent): ?string
    {
        $example = json_decode($content ?? '');
        $otherExample = json_decode($otherContent ?? '');
        if ($example === null || $otherExample === null) {
            return $content;
        }

        $mergedExample = static::mergeExampleValues($example, $otherExample);
        if ($mergedExample == $example) {
            return $content;
        }

        return json_encode(
            $mergedExample,
            JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Adds to $value the keys that only $otherValue has, keeping the values of $value. Scribe reads only the first
     * item of a list to build the schema of its items, so the other items of both lists are merged into that one.
     * An empty list, a null or a value of another type stays as it is: filling it would change a type that the
     * GraphQL schema already publishes (an empty list is typed as a list of JSON).
     */
    protected static function mergeExampleValues(mixed $value, mixed $otherValue): mixed
    {
        if ($value instanceof \stdClass && $otherValue instanceof \stdClass) {
            $mergedValue = clone $value;
            foreach (get_object_vars($otherValue) as $key => $otherItem) {
                $mergedValue->{$key} = property_exists($mergedValue, $key)
                    ? static::mergeExampleValues($mergedValue->{$key}, $otherItem)
                    : $otherItem;
            }

            return $mergedValue;
        }

        if (is_array($value) && is_array($otherValue) && $value !== []) {
            $otherItems = array_merge(array_slice($value, 1), $otherValue);
            foreach ($otherItems as $otherItem) {
                $value[0] = static::mergeExampleValues($value[0], $otherItem);
            }

            return $value;
        }

        return $value;
    }

    /**
     * @param array{
     *     test_class: string,
     *     test_class_docblock?: string|null,
     *     test_method: string,
     *     test_method_docblock?: string|null
     * } $testResult
     * @return array{method: DocBlock, class: ?DocBlock}
     */
    public static function getTestDocBlocks(Route $route, array $testResult): array
    {
        if (
            ($testResult['test_method_docblock'] ?? null) !== null ||
            ($testResult['test_class_docblock'] ?? null) !== null
        ) {
            return [
                'method' => new DocBlock($testResult['test_method_docblock'] ?? ''),
                'class' => new DocBlock($testResult['test_class_docblock'] ?? ''),
            ];
        }

        $testClass = $testResult['test_class'];
        $testMethod = $testResult['test_method'];

        if (class_exists($testClass) && method_exists($testClass, $testMethod)) {
            return RouteDocBlocker::getDocBlocks($route, [$testClass, $testMethod]);
        }

        return [
            'method' => new DocBlock(''),
            'class' => new DocBlock(''),
        ];
    }

    public static function decodeFile($filepath)
    {
        return json_decode(File::get($filepath), true);
    }
}
