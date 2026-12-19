<?php

// Japanese messages for the rules used so far. Missing keys fall back to `en`.
return [
    'confirmed' => ':attributeが確認用の値と一致しません。',
    'email' => ':attributeは有効なメールアドレスで入力してください。',
    'lowercase' => ':attributeは小文字で入力してください。',
    'max' => [
        'string' => ':attributeは:max文字以内で入力してください。',
    ],
    'min' => [
        'string' => ':attributeは:min文字以上で入力してください。',
    ],
    'required' => ':attributeを入力してください。',
    'string' => ':attributeは文字列で入力してください。',
    'unique' => 'この:attributeは既に使われています。',
    'password' => [
        'letters' => ':attributeには英字を1文字以上含めてください。',
        'mixed' => ':attributeには大文字と小文字をそれぞれ1文字以上含めてください。',
        'numbers' => ':attributeには数字を1文字以上含めてください。',
        'symbols' => ':attributeには記号を1文字以上含めてください。',
        'uncompromised' => 'この:attributeは漏えいしたことがあるため使えません。別のものを指定してください。',
    ],

    'attributes' => [
        'name' => '名前',
        'email' => 'メールアドレス',
        'password' => 'パスワード',
        'password_confirmation' => 'パスワード（確認）',
    ],
];
