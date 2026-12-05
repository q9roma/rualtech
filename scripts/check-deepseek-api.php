<?php
// Opt-in, fixed public smoke checks. Never bootstrap project prompts, jobs or catalogue data.
// One request per operation, no retry, no response bodies or credentials printed/stored.
require dirname(__DIR__).'/vendor/autoload.php';

if (($argv[1] ?? '') !== '--live-public-only') {
    fwrite(STDERR, "Use --live-public-only for exactly three fixed public requests.\n");
    exit(1);
}
try {
    $settings=Dotenv\Dotenv::parse(file_get_contents(dirname(__DIR__).'/.env'));
    $key=trim((string)($settings['DEEPSEEK_API_KEY']??''));
} catch (Throwable) { fwrite(STDERR,"Cannot parse local environment.\n");exit(1); }
if($key===''){fwrite(STDERR,"DEEPSEEK_API_KEY is not configured.\n");exit(1);}
$client=new GuzzleHttp\Client(['base_uri'=>'https://api.deepseek.com','allow_redirects'=>false,'http_errors'=>false,'connect_timeout'=>10,'timeout'=>45]);
$checks=[
    'generation'=>['/chat/completions',['model'=>'deepseek-flash','messages'=>[['role'=>'user','content'=>'Reply with OK.']],'thinking'=>['type'=>'disabled'],'max_tokens'=>16,'stream'=>false]],
    'search'=>['/v1/tools/search',['query'=>'DeepSeek API documentation','count'=>1]],
    'fetch'=>['/v1/tools/fetch',['url'=>'https://api-docs.deepseek.com/']],
];
$failed=false;
foreach($checks as $operation=>[$path,$payload]){
    $started=microtime(true);
    try {
        $response=$client->post($path,['headers'=>['Authorization'=>'Bearer '.$key,'Accept'=>'application/json'],'json'=>$payload]);
        $status=$response->getStatusCode();$data=json_decode((string)$response->getBody(),true);
        $valid=$status===200&&match($operation){
            'generation'=>trim((string)($data['choices'][0]['message']['content']??''))==='OK.'||trim((string)($data['choices'][0]['message']['content']??''))==='OK',
            'search'=>is_array($data['results']??null)&&count($data['results'])>0,
            'fetch'=>is_string($data['content']??null)&&trim($data['content'])!=='',
        };
        echo json_encode(['operation'=>$operation,'http_status'=>$status,'valid_response'=>$valid,'elapsed_seconds'=>round(microtime(true)-$started,2)]).PHP_EOL;
        $failed=$failed||!$valid;
    }catch(Throwable $error){
        $context=method_exists($error,'getHandlerContext')?$error->getHandlerContext():[];
        echo json_encode(['operation'=>$operation,'transport_error'=>true,'curl_errno'=>$context['errno']??null,
            'elapsed_seconds'=>round(microtime(true)-$started,2)]).PHP_EOL;$failed=true;
    }
}
exit($failed?1:0);
