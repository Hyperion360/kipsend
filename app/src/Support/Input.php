<?php // app/src/Support/Input.php
namespace App\Support;

use Kip\Http\Request;

/** One text field from a request. `?q[]=x` makes PHP hand over a list, which Request::str() turns into "Array" with a warning. */
final class Input
{
    public static function str(Request $request, string $key): string
    {
        $value = $request->input($key);
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
