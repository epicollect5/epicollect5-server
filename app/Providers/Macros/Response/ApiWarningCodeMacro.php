<?php

namespace ec5\Providers\Macros\Response;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\ServiceProvider;

/**
 * Macro: Response::apiWarningCode($httpStatusCode, $errors, $warning = null)
 *
 * Envelopes a set of already-formatted error objects (the shape produced by
 * apiErrorCode / apiSchemaError) into a JSON:API error response, embedding the
 * optional legacy-auto-fix warning inside each error object.
 *
 * Usage:
 *   return Response::apiWarningCode('400', $formattedErrors, $warning);
 */
class ApiWarningCodeMacro extends ServiceProvider
{
    public function boot(): void
    {
        Response::macro('apiWarningCode', function (
            string $httpStatusCode,
            array $errors,
            ?string $warning = null
        ) {
            if ($warning !== null) {
                foreach ($errors as &$error) {
                    $error['warning'] = $warning;
                }
                unset($error);
            }

            return new JsonResponse(
                ['errors' => $errors],
                (int) $httpStatusCode,
                ['Content-Type' => 'application/vnd.api+json; charset=utf-8'],
                0
            );
        });
    }
}
