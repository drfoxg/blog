<?php

namespace App\Http\Requests\V2;

use App\Services\Fiontech\ConsentDocuments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:100'],
            'message' => ['required', 'string', 'max:2000'],
            'contact_method' => ['required', 'in:call,telegram,max'],
            'email' => [Rule::requiredIf(fn () => true === $this->input('mail_data_consent')), 'nullable', 'email:rfc', 'max:255'],
            'request_key' => ['required', 'uuid'],
            'contact_consent' => ['required', function ($attribute, $value, $fail) {if (true !== $value) { $fail('Необходимо согласие на обработку данных заявки.'); }}],
            'contact_consent_version' => ['required', 'string', Rule::in([ConsentDocuments::version('contact')])],
            'mail_data_consent' => ['sometimes', function ($attribute, $value, $fail) {
                if (!is_bool($value) || ($value && !ConsentDocuments::enabled('subscription'))) {
                    $fail('Подписка недоступна. Снимите отметку, чтобы отправить заявку.');
                }
            }],
            'mail_data_consent_version' => [Rule::excludeIf(fn () => true !== $this->input('mail_data_consent')), 'required', 'string', Rule::in([ConsentDocuments::version('mail-data')])],
            'phone' => ['exclude_unless:contact_method,call,max', 'required', 'string', 'regex:/^\+?[0-9]{7,15}$/D'],
            'telegram' => ['exclude_unless:contact_method,telegram', 'required', 'string', 'regex:/^@[A-Za-z0-9_]{1,32}$/D'],
        ];
    }

    public function messages(): array
    {
        return [
            'username.required' => 'Укажите ваше имя.',
            'username.max' => 'Имя слишком длинное.',
            'message.required' => 'Напишите сообщение.',
            'message.max' => 'Сообщение слишком длинное.',
            'contact_method.required' => 'Выберите способ связи.',
            'contact_method.in' => 'Выберите допустимый способ связи.',
            'email.required' => 'Укажите email для подписки или снимите отметку',
            'contact_consent.required' => 'Необходимо согласие на обработку данных заявки.',
            'contact_consent_version.in' => 'Редакция согласия изменилась. Ознакомьтесь с новым текстом.',
            'mail_data_consent_version.in' => 'Редакция согласия изменилась. Ознакомьтесь с новым текстом или снимите отметку.',
            'email.email' => 'Укажите корректный адрес электронной почты.',
            'email.max' => 'Адрес электронной почты слишком длинный.',
            'phone.required' => 'Укажите номер телефона.',
            'phone.regex' => 'Укажите от 7 до 15 цифр номера телефона.',
            'telegram.required' => 'Укажите имя в Telegram.',
            'telegram.regex' => 'Укажите имя пользователя, например @username.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        if (is_string($phone) && mb_strlen($phone) <= 32) {
            $this->merge(['phone' => preg_replace('/[\s()\-]/u', '', $phone)]);
        }

        $telegram = $this->input('telegram');
        if (is_string($telegram) && preg_match('/^@?[A-Za-z0-9_]{1,32}$/D', $telegram)) {
            $this->merge(['telegram' => '@'.ltrim($telegram, '@')]);
        }
    }
}
