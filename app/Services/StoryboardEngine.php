<?php
namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class StoryboardEngine
{
    private string $preferredMode='auto';
    private string $videoMode='short';
    private string $frameRatio='landscape';
    private string $stylePreset='custom';
    public function setCreativeContext(string $ratio,string $stylePreset,mixed $unusedLegacySkills=null):void
    {
        $this->frameRatio=in_array($ratio,['landscape','portrait'],true)?$ratio:'landscape';
        $this->stylePreset=array_key_exists($stylePreset,CreativeLibrary::styles())?$stylePreset:'custom';
    }
    private array $existingAssets=[];

    public function setExistingAssets(iterable $assets):void
    {
        $this->existingAssets=[];
        foreach($assets as $asset){
            if(!in_array($asset->type,['character','scene','prop'],true))continue;
            $item=['id'=>(int)($asset->id??0),'type'=>$asset->type,'name'=>$asset->name,
                'description'=>mb_substr((string)$asset->description,0,500)];
            if($asset->type==='character'&&trim((string)($asset->voice_description??''))!=='')
                $item['voice_description']=mb_substr((string)$asset->voice_description,0,240);
            $this->existingAssets[]=$item;
            if(count($this->existingAssets)>=60)break;
        }
    }

    public function setVideoMode(string $mode):void {
        $this->videoMode=VideoProfile::normalize($mode);
    }
    public function setMode(string $mode):void {
        $this->preferredMode=in_array($mode,['auto','talking','mixed'],true)?$mode:'auto';
    }
    private function setting(string $key): ?string
    {
        return ScopedSettings::model($key);
    }

    public function generate(string $script, string $style, int $limit): array
    {
        $apiKey=$this->setting('ai.text.api_key') ?: $this->setting('ai.api_key');
        if (!$apiKey) throw new RuntimeException('请先在「模型设置 → 文本模型」保存 API Key');
        try { $apiKey=Crypt::decryptString($apiKey); }
        catch (\Throwable $e) { throw new RuntimeException('文本 API Key 无法解密，请检查 APP_KEY 并重新保存密钥'); }

        $base=rtrim($this->setting('ai.text.api_base') ?: $this->setting('ai.api_base') ?: 'https://api.openai.com/v1','/');
        $model=trim($this->setting('ai.text.model') ?: $this->setting('ai.model') ?: '');
        if ($model==='') throw new RuntimeException('请先填写文本模型名称');
        // Private-network and redirect protection; the admin may configure public HTTPS OpenAI-compatible APIs.
        $endpoint=ModelEndpoint::parse($base);
        $base=$endpoint['base'];
        $transport=ModelEndpoint::options($endpoint);
        $systemPrompt=PromptPresets::active('script')."\n".
            CreativeLibrary::stylePrompt($this->stylePreset)."\n".
            "【不可省略的系统要求】分镜页不显示独立的台词/开口前动作/声音形式编辑框，但必须在每个镜头的 JSON 中继续完整输出 dialogue、action_before、delivery。原剧本中出现的说话、人物之间的问答、对镜头口播、画外音均不得遗漏。对白必须保留人物名、原话、发言顺序与停顿，禁止统一改成旁白；画面 visual 要交代谁看向谁、边做什么动作边说话。注意区分“监控画面：”“画面内容：”等说明字段与真正说话人，不能把每个冒号前的文字当人名。短视频不生成字幕；背景音乐默认不生成。这个规则优先于其他旧模板或自定义提示词。";
        $mode=$this->preferredMode;
        $short=$this->videoMode==='short';
        $profileRule=$short
            ?"【短视频默认模式】按原剧本的时间先后顺序组织分镜，尽量保留原始标题、画面文案、动作细节和台词字句，不要自行重写成统一模板。相邻镜头由程序根据所选 15 秒或 30 秒上限计算能否合并；不要因相同场景、机位或人物动作等理由主动删改镜头内容，也不要自行添加连接文字。台词按人物原话和发言顺序保留。每镜给出真实估计时长，禁止生成字幕。"
            :"【正常故事片模式】保持原有完整叙事、情绪铺垫、画面调度和镜头拆分方式，不强行压缩和合并；允许镜头表达表情和先后动作。";
        $prompt="请按剧本输出分镜、人物、场景和道具清单。\n".$profileRule."\n".
          "风格：{$style}；画幅：".FrameProfile::label($this->frameRatio).
          "，".FrameProfile::prompt($this->frameRatio)."；每镜最长：{$limit}秒；创作类型偏好：{$mode}（auto 为模型识别）。\n".
          "script_mode 只能 talking 或 mixed：talking 表示主要对镜头讲话的纯口播；mixed 表示画面文案、情节/产品展示配合口播或画外音。\n".
          "镜头字段（全部必需）：title, visual, dialogue, action_before, estimated_seconds, on_screen_text, delivery, asset_names。注意：页面隐藏对白/声音输入框只是简化交互，绝不是要省略声音内容。".
          "逐镜声音/台词要求：如原稿有人说话，dialogue 必须写入原句，格式为“人物名：说的内容”，多人按时间顺序用换行分隔；不能把原对白只写在 visual 而留空 dialogue。无人物说话但有讲解，使用 voiceover 并在 dialogue 记录“旁白：原话”。没有任何台词才能用 none 并将 dialogue 置空。delivery 必须逐镜根据说话对象选择：conversation=人物之间自然对话（彼此对视），on_camera=人物面对镜头向观众口播，voiceover=画外音/旁白，none=确实无人说话。角色可以边动作边说话，动作不必单独分镜；visual 必须说明谁说话、看谁、做什么动作；只有必须先完成的动作才写入 action_before，其他填空字符串。禁止把人物互相交流误标为 on_camera。\n".
          "【冒号字段不是说话人】原稿的“监控画面：”“画面呈现：”“画面内容：”“镜头画面：”“动作描述：”“产品展示：”“屏幕内容：”“环境音效：”“拍摄提示：”等均是画面、声音或拍摄说明，不是角色姓名。这些字段的内容要归入 visual、场景或动作，不要硬塞到 dialogue。不要仅凭冒号（：或 :）就判断前面的词是说话人；先根据上下文区分人物对话和栏目说明。\n".
          "短视频 on_screen_text 必须为空字符串，不得生成字幕或叠加文字；背景音乐默认不生成。正常故事片保留原有叙事节奏。\n".
          "短视频分镜除了 scene，还要给出 camera_setup（机位/景别，如中景或特写）、characters（镜头中实际出现的角色数组）、time_anchor（时间段，如白天/夜晚）、cut_required（必须切镜的布尔值）。相同场景但镜头景别不同、人物缺乏连续位置、时间发生跳跃、动作需要专门切镜时 cut_required=true。不要为了合并而捏造连续性。\n".
          "镜头字段 asset_names：引用本次返回的 assets 数组中的名称列表；按 AI 判断列出本镜实际出镜的人物、场景和道具，不因同品牌就加入没出镜的包装或 Logo；可以是空数组。\n".
          "镜头可选字段 scene：连续地点布景的固定名称；同场景多个镜头使用完全一致的 scene。对白允许多个说话人，dialogue 同一字段逐行标注‘人物：台词’，不得更改顺序。\n".
          "角色、场景和道具字段：type (character|scene|prop), name, description, voice_description, source_kind (upload|generate), existing_asset_id（已有同一身份及造型时填提供的数字 ID，否则填 null）。同一身份及造型使用同一个命名资产，description 保存该资产的固定外观；人物 voice_description 保存稳定的声音特征。不同镜头按实际需要引用同一资产，不重复创建同一人物。".
          "Logo、品牌标识、真实产品和具体型号/包装等 source_kind 必须是 upload，并独立列入资产；其他可生成的人物、非品牌场景与道具为 generate。\n".
          "仅输出 JSON：".
          '{"script_mode":"talking|mixed","shots":[{"title":"镜头","scene":"场景名","camera_setup":"中景","characters":["悟空","八戒"],"time_anchor":"白天","cut_required":false,"asset_names":["悟空","大棚"],"visual":"画面动作","dialogue":"悟空：台词\\n八戒：台词","action_before":"必须先做的动作或空","on_screen_text":"画面文案或空","delivery":"on_camera|conversation|voiceover|none","estimated_seconds":8}],'.
          '"assets":[{"type":"character|scene|prop","name":"名称","description":"外观","voice_description":"人物声音","source_kind":"upload|generate","existing_asset_id":null}]}'.
          "\n台词和动作按发生顺序，禁止添加剧本中未出现的角色，不要遗漏原稿。\n剧本：\n".$script;
        if($this->existingAssets!==[])
            $prompt.="\n项目已有的资产设定（只引用当前剧本确实需要的资产，不要为了复用而改变原剧本）：\n".
                json_encode($this->existingAssets,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE).
                "\n同一人物和造型沿用已有资产名称、existing_asset_id 及固定外观、声音；不同造型、不同场景、不同型号或无法确定同一身份时 existing_asset_id 必须为 null。镜头 asset_names 仍使用本次 assets 中的名称，不得凭空编造 ID。";
        ModelUsage::reserve('text');
        $res=Http::withToken($apiKey)->acceptJson()->asJson()
            ->withoutRedirecting()->withOptions($transport)->connectTimeout(15)->timeout(145)
            ->retry(ModelUsage::shared('text')?1:2,2000,static function($exception): bool {
                return $exception instanceof \Illuminate\Http\Client\ConnectionException ||
                    ($exception instanceof \Illuminate\Http\Client\RequestException &&
                     in_array($exception->response->status(),[408,429,500,502,503,504],true));
            },throw:false)
            ->post($base.'/chat/completions',[
                'model'=>$model,
                'messages'=>[['role'=>'system','content'=>$systemPrompt],['role'=>'user','content'=>$prompt]],
                'temperature'=>0.3,
            ]);
        if (!$res->successful()) throw new RuntimeException('AI 接口请求失败（HTTP '.$res->status().'），请检查模型配置和余额');
        $raw=$res->json('choices.0.message.content');
        if (is_array($raw)) {
            $raw=implode("\n",array_map(static fn($p)=>is_array($p)?(string)($p['text']??''):'',$raw));
        }
        if (!is_string($raw) || trim($raw)==='') throw new RuntimeException('AI 返回了空内容');
        $raw=trim(preg_replace('/^.*?\\x60\\x60\\x60(?:json)?\\s*|\\s*\\x60\\x60\\x60\\s*$/su','',$raw));
        try { $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new RuntimeException('AI 返回的分镜不是有效 JSON，请重试'); }
        if (!is_array($data) || empty($data['shots']) || !is_array($data['shots'])) {
            throw new RuntimeException('AI 返回的 JSON 缺少 shots 分镜数组');
        }
        $detected=$mode!=='auto'?$mode:(is_string($data['script_mode']??null)?$data['script_mode']:'');
        if(!in_array($detected,['talking','mixed'],true))
            $detected=preg_match('/纯口播|面对镜头|口播稿|对镜头讲话/u',$script)&&
                !preg_match('/画面文案|字幕展示|旁白|画外音|B-roll/u',$script)
                ?'talking':'mixed';
        $shots=$this->splitShots($data['shots'],$style,$limit,$detected);
        if($short){
            $shots=$this->compactShots($shots,$limit);
            foreach($shots as &$shot)$shot['prompt']=$this->shortShotPrompt($shot,$style);
            unset($shot);
        }
        foreach($shots as &$shot){
            foreach(['scene_key','camera_key','time_key','characters','cut_required'] as $temp)
                unset($shot[$temp]);
        }
        unset($shot);
        return ['shots'=>$shots,
            'assets'=>$this->normalizeAssets($data['assets']??[], $style),
            'script_mode'=>$detected];
    }

    private function splitShots(array $items, string $style, int $limit,string $mode): array
    {
        $result=[];
        foreach (array_slice($items,0,120) as $item) {
            if (!is_array($item)) continue;
            $title=mb_substr(ModelResponseText::read($item['title']??'新镜头','镜头标题'),0,190);
            $visual=ModelResponseText::read($item['visual']??'','画面');
            if ($visual==='') continue;
            $dialogue=ModelResponseText::read($item['dialogue']??'','台词');
            $pre=ModelResponseText::read($item['action_before']??'','动作');
            $short=$this->videoMode==='short';
            $scene=mb_substr(ModelResponseText::read($item['scene']??'','场景'),0,190);
            $onScreen=$short?'':mb_substr(ModelResponseText::read($item['on_screen_text']??'','画面文字'),0,5000);
            $delivery=ShotDelivery::normalize(
                $item['delivery']??null,$dialogue,$visual,
                $mode==='talking'?'on_camera':'voiceover'
            );
            $estimated=max(3,min(300,(is_numeric($item['estimated_seconds']??null)?(int)$item['estimated_seconds']:6)));
            // For speaking shots reserve a little time for pre-dialogue movements.
            // 3.5 Chinese characters/sec is an editable planning estimate, not audio measurement.
            $maxChars=max(8,(int)floor(($limit-($pre!==''?3:($short?0:1)))*3.5));
            $parts=$dialogue!==''?$this->splitDialogue($dialogue,$maxChars):[''];
            if ($dialogue==='' && $estimated>$limit) $parts=array_fill(0,(int)ceil($estimated/$limit),'');
            foreach ($parts as $i=>$part) {
                $partPre=$i===0?$pre:'';
                $spoken=preg_replace('/(^|\R)[^\r\n：:]{1,25}[：:]/u','$1',$part);
                $duration=$part!==''?max(3,(int)ceil(mb_strlen(preg_replace('/[\\s，。！？!?、；：:“”"‘’]/u','',$spoken))/3.5)+($partPre!==''?3:($short?0:1))):(int)ceil($estimated/count($parts));
                $duration=min($limit,max(3,$duration));
                $suffix=count($parts)>1?' · '.($i+1).'/'.count($parts):'';
                $shotTitle=mb_substr($title,0,190-mb_strlen($suffix)).$suffix;
                $result[]=[
                    'title'=>$shotTitle,'scene_key'=>$scene,
                    'camera_key'=>mb_substr(ModelResponseText::read($item['camera_setup']??'','景别'),0,90),
                    'time_key'=>mb_substr(ModelResponseText::read($item['time_anchor']??'','时间'),0,90),
                    'characters'=>$item['characters']??[],
                    'cut_required'=>filter_var($item['cut_required']??false,FILTER_VALIDATE_BOOLEAN),
                    'asset_names'=>is_array($item['asset_names']??null)
                        ?array_values(array_filter(array_map(
                            static fn($value)=>is_string($value)?mb_substr(trim($value),0,190):'',
                            array_slice($item['asset_names'],0,100)
                        ))):null,
                    'visual'=>$visual,
                    'dialogue'=>$part,'action_before'=>$partPre,
                    'on_screen_text'=>$onScreen,'delivery'=>$delivery,
                    'duration_seconds'=>$duration,
                    'prompt'=>"画风：{$style}\n画幅：".FrameProfile::prompt($this->frameRatio).
                        "\n镜头：{$shotTitle}\n画面：{$visual}\n".
                        ($partPre!==''?"先完成：{$partPre}\n":'').
                        ($part!==''?"对白：{$part}\n":'').
                        ($onScreen!==''?"画面文字：{$onScreen}\\n":'').
                        "表达方式：{$delivery}\\n".
                        "时长：{$duration}秒。保持角色服装、场景、光线和前后镜头连续性。",
                ];
                if (count($result)>=500) break 2;
            }
        }
        if (!$result) throw new RuntimeException('AI 未返回有效镜头');
        return $result;
    }

    /**
     * In short-video mode, join adjacent shots strictly by the summed
     * original durations and selected cap. Never rewrite scene copy.
     */
    private function compactShots(array $shots,int $limit):array
    {
        $combined=[];
        foreach($shots as $shot){
            $last=count($combined)-1;
            if($last>=0 && ShotContinuity::canMerge($combined[$last],$shot,$limit)){
                $combined[$last]=ShotContinuity::merge($combined[$last],$shot);
                continue;
            }
            $combined[]=$shot;
        }
        return $combined;
    }

    private function shortShotPrompt(array $shot,string $style):string
    {
        $parts=[
            '项目画风：'.$style,
            '画幅：'.FrameProfile::prompt($this->frameRatio),
            '镜头：'.$shot['title'],
            '画面与连续动作：'.$shot['visual'],
        ];
        if(trim((string)($shot['action_before']??''))!=='' &&
            !ShotText::dialogueCoveredByVisual((string)$shot['visual'],(string)$shot['action_before']))
            $parts[]='必须在开口之前完成的动作：'.$shot['action_before'];
        $missing=ShotText::missingDialogueLines((string)$shot['visual'],(string)($shot['dialogue']??''));
        if($missing!==[])
            $parts[]='人物台词（按原顺序）：'.implode("\n",$missing);
        $parts[]='声音呈现：'.ShotDelivery::label((string)$shot['delivery']);
        $parts[]='目标时长：'.$shot['duration_seconds'].'秒。';
        $parts[]='同镜头可以一边做动作一边说话；保持角色和道具位置连续，不另加转场、字幕或画面文字。';
        return implode("\n",$parts);
    }

    private function splitDialogue(string $text,int $maxChars):array
    {
        if(mb_strlen($text)<=$maxChars)return [$text];
        // For alternating speakers preserve the name on every split segment.
        // Never let a sentence boundary silently transfer lines to another voice.
        $lines=preg_split('/\R/u',$text,-1,PREG_SPLIT_NO_EMPTY);
        if(count($lines)>1 && preg_match('/^[^\r\n：:]{1,25}[：:]/u',trim($lines[0]))){
            $chunks=[];$buffer='';
            foreach($lines as $line){
                $line=trim($line);
                if($line==='')continue;
                if(preg_match('/^([^：:\r\n]{1,25}[：:])\s*(.*)$/us',$line,$match)){
                    $prefix=$match[1];$remaining=$match[2];
                    $width=max(6,$maxChars-mb_strlen($prefix));
                    do{
                        $part=$prefix.mb_substr($remaining,0,$width);
                        $remaining=mb_substr($remaining,$width);
                        if(mb_strlen($buffer."\n".$part)>$maxChars&&$buffer!==''){
                            $chunks[]=$buffer;$buffer='';
                        }
                        $buffer.=($buffer!==''?"\n":'').$part;
                    }while($remaining!=='');
                }else{
                    if($buffer!==''){$chunks[]=$buffer;$buffer='';}
                    $chunks[]=$line;
                }
            }
            if($buffer!=='')$chunks[]=$buffer;
            return $chunks?:[$text];
        }
        $sentences=preg_split('/(?<=[。！？!?；;])\s*/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[$text];
        $parts=[];$buffer='';
        foreach($sentences as $sentence){
            while(mb_strlen($sentence)>$maxChars){
                if($buffer!==''){$parts[]=$buffer;$buffer='';}
                $parts[]=mb_substr($sentence,0,$maxChars);
                $sentence=mb_substr($sentence,$maxChars);
            }
            if(mb_strlen($buffer.$sentence)>$maxChars&&$buffer!==''){$parts[]=$buffer;$buffer='';}
            $buffer.=$sentence;
        }
        if($buffer!=='')$parts[]=$buffer;
        return $parts?:[$text];
    }

    private function normalizeAssets(mixed $assets,string $style): array
    {
        if (!is_array($assets)) return [];
        $result=[];$seen=[];
        foreach (array_slice($assets,0,100) as $asset) {
            if (!is_array($asset)) continue;
            $type=(is_string($asset['type']??null)?$asset['type']:'');
            if (!in_array($type,['character','scene','prop'],true)) continue;
            $name=mb_substr(ModelResponseText::read($asset['name']??'','资产名称'),0,190);
            if ($name==='' || isset($seen[$type.'|'.$name])) continue;
            $seen[$type.'|'.$name]=true;
            $desc=ModelResponseText::read($asset['description']??'','资产描述');
            $hint=(is_string($asset['source_kind']??null)?$asset['source_kind']:'');
            $source=AssetOrigin::needsUpload($type,$name,$desc,$hint)?'upload':'generate';
            $result[]=['type'=>$type,'name'=>$name,'description'=>$desc,
                'source_kind'=>$source,'image_status'=>'pending','frame_ratio'=>'inherit',
                'existing_asset_id'=>filter_var($asset['existing_asset_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:null,
                'voice_description'=>$type==='character'?ModelResponseText::read($asset['voice_description']??'','声音描述'):null,
                'prompt'=>"{$style}，".($type==='character'?'人物三视图：正面、左侧面、背面，白色背景，完整全身，角色一致性。':($type==='scene'?'环境概念图，广角建立镜头，无人物：':'道具设计图，清晰产品细节：')).$name.'。'.$desc];
        }
        return $result;
    }
}
