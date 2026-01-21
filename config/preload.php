<?php
/*
必ず読み込まれるファイルは読み込んでおく
(autoloadのオーバーヘッドを少しでも減らす)
*/
namespace Wm;

require_once LIB_PATH.'Wm/Extensions/TwigExtension.php';
require_once LIB_PATH.'Wm/Http/DeviceDetector.php';
require_once LIB_PATH.'Wm/Http/Middleware.php';
require_once LIB_PATH.'Wm/Http/Request.php';
require_once LIB_PATH.'Wm/Http/Response.php';
require_once LIB_PATH.'Wm/Http/Router.php';
require_once LIB_PATH.'Wm/Http/Session.php';
require_once LIB_PATH.'Wm/Http/Url.php';
require_once LIB_PATH.'Wm/Interfaces/DebuggerInterface.php';
require_once LIB_PATH.'Wm/Interfaces/ExceptionHandlerInterface.php';
require_once LIB_PATH.'Wm/Interfaces/HttpMiddlewareInterface.php';
require_once LIB_PATH.'Wm/Interfaces/LoggerInterface.php';
require_once LIB_PATH.'Wm/App.php';
require_once LIB_PATH.'Wm/Container.php';
require_once LIB_PATH.'Wm/Debugger.php';
require_once LIB_PATH.'Wm/Exception.php';
require_once LIB_PATH.'Wm/ExceptionHandler.php';
require_once LIB_PATH.'Wm/Logger.php';
require_once LIB_PATH.'Wm/Mail.php';
require_once LIB_PATH.'Wm/PageController.php';
require_once LIB_PATH.'Wm/Setting.php';
require_once LIB_PATH.'Wm/ViewController.php';
require_once LIB_PATH.'Wm/ViewPackage.php';

// optional
/*
require_once LIB_PATH.'Wm/Form/Form.php';
require_once LIB_PATH.'Wm/Form/Element.php';
require_once LIB_PATH.'Wm/Form/Filter.php';
require_once LIB_PATH.'Wm/Form/Validator.php';
require_once LIB_PATH.'Wm/Form/Session.php';
require_once LIB_PATH.'Wm/Http/CookieArray.php';
*/
require_once LIB_PATH.'Wm/Cache.php';
require_once LIB_PATH.'Wm/Db.php';
require_once LIB_PATH.'Wm/File.php';
//require_once LIB_PATH.'Wm/FileCache.php';
//require_once LIB_PATH.'Wm/RetryCounter.php';
//require_once LIB_PATH.'Wm/Notice.php';
require_once LIB_PATH.'Wm/Storage.php';

// app
require_once LIB_PATH.'App/App.php';
require_once LIB_PATH.'App/AppException.php';
require_once LIB_PATH.'App/Cache.php';
require_once LIB_PATH.'App/CacheRedis.php';
require_once LIB_PATH.'App/Db.php';
require_once LIB_PATH.'App/PageControllerBase.php';
require_once LIB_PATH.'App/PageControllerBaseApi.php';
//require_once LIB_PATH.'App/PageControllerBaseS01.php';
//require_once LIB_PATH.'App/PageControllerBaseS01Api.php';
require_once LIB_PATH.'App/Model/Base.php';
require_once LIB_PATH.'App/Mdb.php';
