<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

class OtherField implements Rule
{
    // Long text in a table cell makes the PDF layout slow, so entries are short.
    public const MAX_TITLE_LENGTH = 255;
    public const MAX_CONTENT_LENGTH = 2000;

    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct()
    {
        //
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
        if (is_string($value))
            return mb_strlen($value) <= self::MAX_CONTENT_LENGTH;
        if (is_array($value) && array_key_exists('title', $value) && array_key_exists('content', $value))
            return is_string($value['title']) && mb_strlen($value['title']) <= self::MAX_TITLE_LENGTH
                && is_string($value['content']) && mb_strlen($value['content']) <= self::MAX_CONTENT_LENGTH;
        return false;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        return 'The :attribute must be a string of at most ' . self::MAX_CONTENT_LENGTH . ' characters, '
            . 'or an object {title, content} of strings of at most ' . self::MAX_TITLE_LENGTH . ' and '
            . self::MAX_CONTENT_LENGTH . ' characters.';
    }
}
