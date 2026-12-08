<?php
namespace App\Services;

use App\Models\{Story, StoryCharacter};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CharacterSets
{
    public const MAIN = 'A distinctive adult adventurer with expressive eyes, practical layered clothing, and a memorable silhouette. Define clear facial features, hairstyle, proportions and distinguishing details.';
    public const MODIFIER = "Use the character's original age, hairstyle, clothing and accessories. Keep the same colors, materials and identifying details in every reference in this set.";

    public function presets(): array
    {
        $poses = [
            ['front','Front view','Turnaround','Full body, directly facing the camera, relaxed neutral standing pose, arms slightly away from the torso, hands and feet visible.'],
            ['front_three_quarter','Front three-quarter view','Turnaround','Full body, turned 45 degrees toward the camera, relaxed neutral standing pose, hands and feet visible.'],
            ['side','Side profile','Turnaround','Full body, exact left-side profile facing left, relaxed neutral standing pose, clear silhouette, hands and feet visible.'],
            ['back_three_quarter','Back three-quarter view','Turnaround','Full body, rear three-quarter view at 45 degrees, relaxed neutral standing pose, show back of clothing and hairstyle.'],
            ['back','Back view','Turnaround','Full body, directly facing away from the camera, relaxed neutral standing pose, show back of clothing, hair and accessories.'],
            ['portrait_front','Front portrait','Portraits','Head-and-shoulders portrait directly facing the camera, neutral relaxed expression, sharply readable facial features.'],
            ['portrait_three_quarter','Three-quarter portrait','Portraits','Head-and-shoulders portrait turned 45 degrees toward the camera, neutral relaxed expression, sharply readable facial features.'],
            ['happy','Happy','Expressions','Head-and-shoulders portrait, three-quarter angle, a natural happy smile with joyful eyes.'],
            ['sad','Sad','Expressions','Head-and-shoulders portrait, three-quarter angle, a visibly sad expression with downcast eyes and softened mouth.'],
            ['angry','Angry','Expressions','Head-and-shoulders portrait, three-quarter angle, an angry expression with furrowed brows and a tense mouth.'],
            ['afraid','Afraid','Expressions','Head-and-shoulders portrait, three-quarter angle, a frightened expression with widened eyes and visible tension.'],
            ['surprised','Surprised','Expressions','Head-and-shoulders portrait, three-quarter angle, a surprised expression with raised eyebrows and slightly open mouth.'],
            ['determined','Determined','Expressions','Head-and-shoulders portrait, three-quarter angle, a determined expression with focused eyes and a firm mouth.'],
            ['action_walking','Walking','Actions','Full-body three-quarter view, walking forward at a natural pace, one foot stepping ahead and the opposite arm swinging forward, balanced relaxed movement, entire silhouette visible.'],
            ['action_running','Running','Actions','Full-body side three-quarter view, running forward with a slight forward lean, one knee driving ahead and opposite arm forward, clear separation of arms and legs, believable balance, no motion blur.'],
            ['action_jumping','Jumping','Actions','Full-body three-quarter view, mid-jump with both feet off the ground, knees bent and arms raised naturally for balance, clear airborne silhouette, hands and feet entirely in frame.'],
            ['action_crouching','Crouching','Actions','Full-body three-quarter view, crouching low with knees bent and feet planted, torso leaning slightly forward and hands held naturally for balance, alert expression, clear readable anatomy.'],
            ['action_kneeling','Kneeling','Actions','Full-body three-quarter view, kneeling on one knee with the other foot planted ahead, upright torso and one hand resting on the raised knee, calm attentive expression.'],
            ['action_sitting','Sitting','Actions','Full-body three-quarter view, sitting naturally on a simple undecorated stool, feet resting on the ground, knees comfortably bent and hands resting on thighs, relaxed posture. Include only the stool as a necessary support.'],
            ['action_reaching','Reaching','Actions','Full-body three-quarter view, reaching upward and forward with one arm toward an unseen shelf, fingers naturally extended, other arm balancing the body, eyes following the reaching hand.'],
            ['action_picking_up','Picking up an object','Actions','Full-body three-quarter view, bending at hips and knees to pick up a small plain object from the ground with one hand, eyes focused on the object, natural hand contact and stable footing.'],
            ['action_carrying','Carrying an object','Actions','Full-body three-quarter view, standing while carrying a small plain box at waist height with both hands, elbows naturally bent, fingers supporting its sides and bottom, posture showing believable weight.'],
            ['action_pushing','Pushing','Actions','Full-body side three-quarter view, pushing a plain waist-high crate with both palms, torso leaning forward, rear leg extended and front knee bent, clear hand contact and believable effort.'],
            ['action_pointing','Pointing','Actions','Full-body three-quarter view, one arm extended to point clearly to the side with the index finger, head and eyes looking in the indicated direction, other arm relaxed, confident balanced stance.'],
            ['action_waving','Waving','Actions','Full-body three-quarter view, greeting with one hand raised beside the head, open palm facing the viewer and fingers naturally separated, friendly expression, other arm resting naturally.'],
        ];
        return array_map(fn($p)=>['key'=>$p[0],'label'=>$p[1],'group'=>$p[2],'prompt'=>$p[3].' One character only, plain light-grey background, soft even studio lighting, consistent anatomy and design, no text, no collage.'], $poses);
    }

    public function definitions(StoryCharacter $character): array
    {
        if ($character->sets !== null) {
            $actions=array_values(array_filter($this->presets(),fn($view)=>$view['group']==='Actions'));
            return array_map(function($set)use($actions){
                $keys=array_column($set['views'],'key');
                foreach($actions as $action)if(!in_array($action['key'],$keys,true))$set['views'][]=$action;
                return $set;
            },$character->sets);
        }
        // Existing characters retain every linked view in a Default set.
        $views=$this->presets();
        foreach($character->views ?? [] as $i=>$view)$views[]=['key'=>'legacy_'.$i,'group'=>'Additional','prompt'=>'Show the character in '.$view['label'].'. Plain background, even lighting, preserve identity.']+$view;
        return [['id'=>'default','name'=>'Default','modifier'=>self::MODIFIER,'views'=>$views]];
    }

    public function save(Story $story, array $input, ?StoryCharacter $character=null): StoryCharacter
    {
        $asset=['nullable','integer',Rule::exists('assets','id')->where('story_id',$story->id)->where(fn($query)=>$query->where('mime','like','image/%'))->whereNull('archived_at')];
        $image=['nullable','integer',Rule::exists('image_generations','id')->where('story_id',$story->id)];
        $rules=[
            'speech_model'=>['sometimes','nullable',Rule::in(SpeechCatalog::MODELS)], 'speech_voice'=>'sometimes|nullable|required_with:speech_model|string|max:200',
            'revision'=>'required|integer|min:0','name'=>'required|string|max:160','full_name'=>'sometimes|nullable|string|max:255','description'=>'required|string|max:5000',
            'original.aspect_ratio'=>['sometimes','nullable','string','max:20','regex:/^(auto|[1-9][0-9]*:[1-9][0-9]*)$/'],
            'sets.*.views.*.aspect_ratio'=>['sometimes','nullable','string','max:20','regex:/^(auto|[1-9][0-9]*:[1-9][0-9]*)$/'],
            'original'=>'nullable|array:asset_id,image_id,aspect_ratio','original.asset_id'=>$asset,'original.image_id'=>$image,
            'sets'=>'required|array|min:1|max:20','sets.*'=>'array:id,name,modifier,views',
            'sets.*.id'=>'required|string|max:80|distinct','sets.*.name'=>'required|string|max:160','sets.*.modifier'=>'required|string|max:2000',
            'sets.*.views'=>'required|array|min:1|max:96','sets.*.views.*'=>'array:key,label,group,prompt,asset_id,image_id,aspect_ratio',
            'sets.*.views.*.key'=>'required|string|max:80','sets.*.views.*.label'=>'required|string|max:160',
            'sets.*.views.*.group'=>'required|in:Turnaround,Portraits,Expressions,Actions,Additional',
            'sets.*.views.*.prompt'=>'required|string|max:2000','sets.*.views.*.asset_id'=>$asset,'sets.*.views.*.image_id'=>$image,
        ];
        $data=validator($input,$rules)->validate();
        foreach($data['sets'] as $set) abort_unless(count(array_unique(array_column($set['views'],'key')))===count($set['views']),422,'View keys must be unique within a set.');
        return DB::transaction(function()use($story,$character,$data){
            $record=$character?StoryCharacter::whereKey($character->id)->where('story_id',$story->id)->lockForUpdate()->firstOrFail():new StoryCharacter(['id'=>\App\Services\NamedIds::next($data['name'],$story),'story_id'=>$story->id,'views'=>[]]);
            abort_if($character && $record->revision!==$data['revision'],409,'This character changed elsewhere. Reload before saving.');
            $record->fill($data);$record->revision=($record->revision??0)+1;$record->save();
            return $record;
        });
    }

    public function prompt(Story $story, StoryCharacter $character, ?array $set, ?array $view): string
    {
        $parts=['Character: '.$character->name, 'Main character prompt: '.$character->description];
        if($set){
            $parts[]='Appearance set: '.$set['name'].'. '.$set['modifier'];
            $parts[]='Pose / expression: '.$view['prompt'];
            $parts[]='Use the original reference image to preserve this character identity. Apply the appearance-set age, clothing and hairstyle changes deliberately; these override conflicting appearance details in the main prompt. Any second reference shows this appearance set. Match that outfit and age. Show one individual only.';
        }else $parts[]='Create the original character reference: one full-body character in a relaxed standing pose, front three-quarter angle, hands and feet visible, neutral expression, plain light-grey background, even lighting, clear facial features, no text or collage.';
        if($story->style)$parts[]='Story visual direction: '.$story->style;
        return implode("\n\n",$parts);
    }
}
