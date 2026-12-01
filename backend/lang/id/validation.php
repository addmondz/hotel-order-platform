<?php

/*
 * Indonesian validation messages (Laravel's built-in rules). Only the rules
 * the app can raise are listed; anything else falls back to English.
 */
return [
    'accepted' => ':attribute harus diterima.',
    'array' => ':attribute harus berupa daftar.',
    'boolean' => ':attribute harus benar atau salah.',
    'date' => ':attribute bukan tanggal yang valid.',
    'date_format' => ':attribute harus berupa tanggal yang valid (TTTT-BB-HH).',
    'before_or_equal' => ':attribute harus tanggal sebelum atau sama dengan :date.',
    'after_or_equal' => ':attribute harus tanggal setelah atau sama dengan :date.',
    'email' => ':attribute harus berupa alamat email yang valid.',
    'file' => ':attribute harus berupa berkas.',
    'image' => ':attribute harus berupa gambar.',
    'in' => ':attribute yang dipilih tidak valid.',
    'integer' => ':attribute harus berupa bilangan bulat.',
    'max' => [
        'array' => ':attribute paling banyak :max item.',
        'file' => ':attribute tidak boleh lebih dari :max kilobyte.',
        'numeric' => ':attribute tidak boleh lebih dari :max.',
        'string' => ':attribute paling banyak :max karakter.',
    ],
    'mimes' => ':attribute harus berupa berkas bertipe: :values.',
    'min' => [
        'array' => ':attribute paling sedikit :min item.',
        'file' => ':attribute paling sedikit :min kilobyte.',
        'numeric' => ':attribute paling sedikit :min.',
        'string' => ':attribute paling sedikit :min karakter.',
    ],
    'numeric' => ':attribute harus berupa angka.',
    'present' => ':attribute harus ada.',
    'regex' => 'Format :attribute tidak valid.',
    'required' => ':attribute wajib diisi.',
    'string' => ':attribute harus berupa teks.',
    'unique' => ':attribute sudah digunakan.',
    'uploaded' => ':attribute gagal diunggah.',

    'attributes' => [
        'amount' => 'Jumlah',
        'paidOn' => 'Tanggal bayar',
        'reference' => 'Referensi',
        'receipt' => 'Bukti pembayaran',
        'username' => 'Nama pengguna',
        'password' => 'Kata sandi',
        'name' => 'Nama',
        'currency' => 'Mata uang',
        'language' => 'Bahasa',
        'reason' => 'Alasan',
    ],
];
