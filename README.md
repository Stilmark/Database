<div align="center">

# Database abstraction for PHP
MySQLi functions, Query builder and Model instance.
    
[![CodeFactor](https://www.codefactor.io/repository/github/stilmark/database/badge)](https://www.codefactor.io/repository/github/stilmark/database)
    
</div>

## Install using composer ##

    composer require stilmark/database

## Basic usage ##

    require('/vendor/autoload.php');

    use Symfony\Component\Dotenv\Dotenv;
    use Stilmark\Database\Dba;

    $dotenv = new Dotenv();
    $dotenv->load(ROOT.'/.env');

    # Build sql queries
    $users = Dba::instance()->table('users')->list();

    # Extend your models on Dbi()
    $users = User::list();

## Raw SQL expressions ##

Values are always escaped. Fixed zero-argument functions such as
`NOW()`/`CURDATE()` remain recognised for backwards compatibility. Any
other raw expression must be wrapped explicitly and must never contain
request data:

    use Stilmark\Database\Dba;

    User::where(['created_at >' => Dba::expr('NOW() - INTERVAL 1 DAY')])->list();
    User::set(['logins' => Dba::expr('logins + 1')])->update($id);

Table, column and JSON-path identifiers are validated; invalid
identifiers throw `InvalidArgumentException`.

## :blue_book: Documentation ##

https://stilmark-projects.gitbook.io/database

