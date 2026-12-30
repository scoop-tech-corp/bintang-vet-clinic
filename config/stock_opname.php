<?php

/*
|--------------------------------------------------------------------------
| Sumber data Stock Opname dari subdomain lain
|--------------------------------------------------------------------------
|
| Koneksi hanya aktif bila nama database-nya diisi di .env dan migration
| stock_opname sudah dijalankan di database tersebut. Saat ini hanya
| bintangvet.stellavet.net yang mengisinya, sehingga hanya admin di sana yang
| melihat cabang dari subdomain lain. Subdomain lainnya hanya melihat cabang
| di database-nya sendiri.
|
*/

return [

    'remote_sources' => array_filter([
        'mysql_second' => env('DB_SECOND_DATABASE') ? 'tanjungduren.stellavet.net' : null,
        'mysql_third'  => env('DB_THIRD_DATABASE') ? 'hellovet.stellavet.net' : null,
        'mysql_forth'  => env('DB_FORTH_DATABASE') ? 'admin.stellavet.net' : null,
    ]),

];
