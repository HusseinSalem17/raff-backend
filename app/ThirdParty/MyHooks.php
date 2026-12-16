<?php

class MyHooks {

    public static function my_hook() {
        if (file_exists('install/index.php') && ! env('LOCAL_DEVELOPMENT', false)) {
            header("location:install/");
            die();
        }
    }

}
?>
