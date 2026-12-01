<?php

namespace App\Rules;

use App\Helpers\ImageVerifier;
use Illuminate\Support\Str;
use Illuminate\Contracts\Validation\Rule;

class Base64Image implements Rule
{
    private $mimes = [];

    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct($mimes = [])
    {
        $this->mimes = $mimes;
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        if (!is_string($value) || $this->checkMime($value) == false)
            return false;

        $bytes = base64_decode(Str::after($value, 'base64,'), true);

        return $bytes !== false && ImageVerifier::mimeType($bytes) !== null;
    }

    protected function checkMime($value) {
        foreach ($this->mimes as $mime) {
            if (Str::startsWith($value, "data:image/{$mime};base64,"))
                return true;
        }
        return false;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        $mimes = implode(', ', $this->mimes);
        return "The :attribute must be a valid {$mimes} image";
    }
}
