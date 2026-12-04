<?php


namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Server as ServerModel;
use App\Services\ServerService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class Server
{
    public function handle(Request $request, Closure $next, ?string $nodeType = null, string $authentication = 'legacy')
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $data = $this->validateRequest($request, $authentication);
        $nodeType = $nodeType === 'v2node' ? null : $nodeType;
        $requestedType = $data['node_type'] ?? null;
        $requestedType = $requestedType === 'v2node' ? null : ServerModel::normalizeType($requestedType);
        abort_if($nodeType !== null && $requestedType !== null && $nodeType !== $requestedType, 422, 'Invalid node type');
        $serverInfo = ServerService::getServer($data['node_id'], $nodeType ?? $requestedType);
        if (!$serverInfo) {
            throw new ApiException('Server does not exist');
        }

        $request->attributes->set('node_info', $serverInfo);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    private function validateRequest(Request $request, string $authentication): array
    {
        $data = $authentication === 'bearer'
            ? ['token' => $request->bearerToken(), 'node_id' => $request->query('node_id'), 'node_type' => $request->query('node_type')]
            : $request->only(['token', 'node_id', 'node_type']);
        return Validator::make($data, [
            'token' => [
                'string',
                'required',
                'max:512',
                function ($attribute, $value, $fail) {
                    $token = admin_setting('server_token');
                    if (!is_string($value) || !is_string($token) || $token === '' || !hash_equals($token, $value)) {
                        $fail("Invalid {$attribute}");
                    }
                },
            ],
            'node_id' => ['required', function ($attribute, $value, $fail) {
                if ((!is_string($value) && !is_int($value)) || strlen((string) $value) > 255) {
                    $fail("Invalid {$attribute}");
                }
            }],
            'node_type' => [
                'nullable',
                function ($attribute, $value, $fail) {
                    if (!is_string($value) || ($value !== 'v2node' && !ServerModel::isValidType($value))) {
                        $fail("Invalid node type specified");
                    }
                },
            ]
        ])->validate();
    }
}
