<?php
namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAllergenRequest extends FormRequest {
    public function rules(): array {
        return [
            'code' => ['required','max:10'],
            'name' => ['required','max:255'],
            'is_active' => ['boolean'],
        ];
    }
}