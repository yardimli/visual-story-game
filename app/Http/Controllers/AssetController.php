<?php
namespace App\Http\Controllers;
use App\Models\{Story,Asset};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
class AssetController extends Controller {
    public function store(Request $request,Story $story) {
        abort_unless($story->user_id===$request->user()->id,404);
        $request->validate(['images'=>'required|array|min:1|max:8','model'=>'nullable|string|max:200','images.*'=>'required|image|mimes:png,jpg,jpeg,webp|max:10240','role'=>'required|in:reference,character,environment,object,style,start,end,scene']);
        try{app(\App\Services\ImageStorage::class)->prepare($story->id);}catch(\RuntimeException $e){throw \Illuminate\Validation\ValidationException::withMessages(['storage'=>$e->getMessage()]);}
        $uploaded=[];
        $model=$request->input('model') ?: ($story->llm_model ?: config('story.default_llm_model'));
        // Captioning is best-effort: provider failures must not discard uploaded images.
        $captions=[];
        foreach($request->file('images') as $file) {
            try {
                $captions[]=app(\App\Services\ImageCaptioner::class)->caption($request->user(),$story,$file,$model);
            } catch(\Throwable $error) {
                $captions[]=null;
                \Illuminate\Support\Facades\Log::warning('Image upload caption unavailable', ['story_id'=>$story->id,'model'=>$model,'exception_type'=>get_class($error)]);
            }
        }
        $paths=[];
        try {
        \Illuminate\Support\Facades\DB::transaction(function()use($request,$story,$captions,$model,&$uploaded,&$paths){
        foreach($request->file('images') as $index=>$file) {
            $path=\App\Services\NamedIds::path('stories/'.$story->id,pathinfo($file->getClientOriginalName(),PATHINFO_FILENAME),$file->extension(),$story);
            $path=$file->storeAs(dirname($path),basename($path),'local');
            if(!$path)throw new \RuntimeException('Could not save the uploaded image.');
            $paths[]=$path;
            $asset=$story->assets()->create(['caption'=>$captions[$index],'caption_model'=>$model,'name'=>$file->getClientOriginalName(),'path'=>$path,'mime'=>$file->getMimeType(),'bytes'=>$file->getSize(),'role'=>$request->role]);
            $library=app(\App\Services\UploadedImageLibrary::class);
            $job=$library->register($story,$asset);
            $uploaded[]=['library_job'=>$job?$library->present($job):null,'id'=>$asset->id,'name'=>$asset->name,'url'=>route('assets.show',$asset),'role'=>$asset->role,'caption'=>$asset->caption,'caption_warning'=>$asset->caption===null?'Image saved without an AI caption. You can add a description manually.':null,'category'=>$asset->role==='character'?'characters':'scene','update_url'=>route('assets.update',$asset),'archived'=>false];
        }
        });
        }catch(\Throwable $error){Storage::disk('local')->delete($paths);throw $error;}
        if($request->expectsJson()) return response()->json(['assets'=>$uploaded,'remaining'=>$request->user()->fresh()->availableCredit()/1000000],201);
        return back()->with('status','Reference images uploaded.');
    }
    public function caption(Request $request, Asset $asset) {
        $story=Story::whereKey($asset->story_id)->where('user_id',$request->user()->id)->firstOrFail();
        $request->validate(['model'=>'nullable|string|max:200']);
        abort_unless(str_starts_with($asset->mime,'image/'),422,'Only images can be captioned.');
        $model=$request->input('model') ?: ($story->llm_model ?: config('story.default_llm_model'));
        $file=new \Symfony\Component\HttpFoundation\File\File(Storage::disk('local')->path($asset->path));
        $caption=app(\App\Services\ImageCaptioner::class)->caption($request->user(),$story,$file,$model);
        \Illuminate\Support\Facades\DB::transaction(function() use($asset,$caption,$model) {
            $asset->update(['caption'=>$caption,'caption_model'=>$model]);
            foreach(\App\Models\ImageGeneration::where('story_id',$asset->story_id)->get() as $job) {
                if(($job->payload['_uploaded']??false) && in_array($asset->id,$job->asset_ids??[],true)) {
                    $payload=$job->payload;
                    $payload['prompt']=$caption;
                    $job->update(['payload'=>$payload]);
                }
            }
        });
        return response()->json(['caption'=>$caption,'remaining'=>$request->user()->fresh()->availableCredit()/1000000]);
    }
    public function update(Request $request,Asset $asset) {
        abort_unless(Story::whereKey($asset->story_id)->where('user_id',$request->user()->id)->exists(),404);
        $data=$request->validate(['name'=>'sometimes|required|string|max:255','archived'=>'sometimes|required|boolean']);
        if(array_key_exists('name',$data)){$asset->name=$data['name'];$asset->custom_name=$data['name'];}
        if(array_key_exists('archived',$data))$asset->archived_at=$data['archived']?now():null;
        $asset->save();
        return response()->json(['name'=>$asset->custom_name??$asset->name,'archived'=>!!$asset->archived_at]);
    }
    public function show(Request $request,Asset $asset) {
        abort_unless(Story::whereKey($asset->story_id)->where('user_id',$request->user()->id)->exists(),404);
        if ($request->boolean('thumbnail')) return app(\App\Services\ImageThumbnails::class)->response($asset->path);
        return Storage::disk('local')->response($asset->path,null,['Content-Type'=>$asset->mime,'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, max-age=3600']);
    }
}
