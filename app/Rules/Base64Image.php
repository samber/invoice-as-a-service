<?php

namespace App\Rules;

use Illuminate\Support\Str;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Http\UploadedFile;

class Base64Image implements Rule
{
    // Dompdf decodes a PNG with an alpha channel pixel by pixel in PHP: cost grows with width x height
    // (a 6000x6000 image took about 10 s), so the canvas is bounded.
    public const MAX_DIMENSION_PX = 2000;

    private $mimes = [];

    private $file;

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
        if ($bytes === false || !$this->withinMaxDimensions($bytes))
            return false;

        $result = validator(
            ['file' => $this->createTemporaryFile($bytes)],
            ['file' => 'image']
        )->passes();
        fclose($this->file);
        return $result;
    }

    // `@` because a truncated image makes getimagesizefromstring emit a warning, which Laravel
    // would turn into a 500 instead of a validation error.
    protected function withinMaxDimensions($bytes)
    {
        $size = @getimagesizefromstring($bytes);

        return $size !== false && $size[0] <= self::MAX_DIMENSION_PX && $size[1] <= self::MAX_DIMENSION_PX;
    }

    protected function checkMime($value) {
        foreach ($this->mimes as $mime) {
            if (Str::startsWith($value, "data:image/{$mime};base64,"))
                return true;
        }
        return false;
    }

    protected function createTemporaryFile($bytes)
    {
        $this->file = tmpfile();
        fwrite($this->file, $bytes);
        return new UploadedFile(stream_get_meta_data($this->file)['uri'], 'image', 'text/plain', null, true);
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
