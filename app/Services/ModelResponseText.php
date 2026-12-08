<?php
namespace App\Services;

use RuntimeException;

/** Accept plain text and ordered text/dialogue lists without losing speaker order. */
final class ModelResponseText
{
    public static function read(mixed $value,string $field,int $depth=0):string
    {
        if($value===null)return '';
        if(is_string($value)||is_int($value)||is_float($value))return trim((string)$value);
        if(is_array($value)&&$depth<5){
            if(array_is_list($value)){
                $lines=[];
                foreach($value as $item){
                    $text=self::read($item,$field,$depth+1);
                    if($text!=='')$lines[]=$text;
                }
                return implode("\n",$lines);
            }
            $textKey=null;
            foreach(['text','content','dialogue','line','speech','description','action','visual','script'] as $key)
                if(array_key_exists($key,$value)){$textKey=$key;break;}
            if($textKey!==null){
                $text=self::read($value[$textKey],$field,$depth+1);
                foreach(['speaker','character','role','name'] as $key){
                    if(!isset($value[$key]))continue;
                    $speaker=self::read($value[$key],$field,$depth+1);
                    if($speaker!==''&&$text!==''&&!str_starts_with($text,$speaker.'：')&&!str_starts_with($text,$speaker.':'))
                        return $speaker.'：'.$text;
                    break;
                }
                return $text;
            }
        }
        throw new RuntimeException('AI 返回的'.$field.'字段格式不正确，请重试或更换兼容模型。');
    }
}
