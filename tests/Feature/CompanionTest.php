<?php
namespace Tests\Feature;
use App\Models\{User,CompanionMessage,Story,LlmRequest};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Cache};
use Illuminate\Support\Str;
use Tests\TestCase;
class CompanionTest extends TestCase {
    use RefreshDatabase;
    public function test_response_limit_defaults_and_user_preferences_reach_provider(): void {
        $u=$this->userAndProvider('Done');
        $this->actingAs($u)->postJson(route('companion.store'),$this->payload())->assertOk();
        Http::assertSent(fn($r)=>$r['max_tokens']===16384);
        $this->put(route('ai.preferences'),['chat_max_output_tokens'=>32768])->assertRedirect();
        $this->assertSame(32768,$u->fresh()->chat_max_output_tokens);
        $this->postJson(route('companion.store'),$this->payload())->assertOk();
        Http::assertSent(fn($r)=>$r['max_tokens']===32768);
        $models=Cache::get('openrouter.models');$models[0]['top_provider']['max_completion_tokens']=8192;Cache::put('openrouter.models',$models,600);
        $this->postJson(route('companion.store'),$this->payload())->assertOk();
        Http::assertSent(fn($r)=>$r['max_tokens']===8192);
        $this->get(route('ai.edit'))->assertOk()->assertSee('Maximum response tokens')->assertSee('32768');
        foreach([0,131073,1.5] as $bad)$this->putJson(route('ai.preferences'),['chat_max_output_tokens'=>$bad])->assertUnprocessable()->assertJsonValidationErrors('chat_max_output_tokens');
        $this->assertSame(32768,$u->fresh()->chat_max_output_tokens);
    }
    public function test_token_limited_replies_fail_without_actionable_proposals_and_keep_usage(): void {
        foreach([false,true] as $streaming){
            $u=$this->userAndProvider('');
            $text='Partial proposal ```json {"changes":[';
            $body=['id'=>'limited','choices'=>[['message'=>['content'=>$text],'finish_reason'=>'length']],'usage'=>['prompt_tokens'=>1000,'completion_tokens'=>500]];
            $wire='data: '.json_encode(['choices'=>[['delta'=>['content'=>$text],'finish_reason'=>'length']]])."\n\n";
            $wire.='data: '.json_encode(['choices'=>[],'usage'=>$body['usage']])."\n\ndata: [DONE]\n\n";
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*/chat/completions'=>Http::response($streaming?$wire:$body)]);
            $response=$this->actingAs($u)->postJson(route('companion.store'),$this->payload()+['stream'=>$streaming]);
            if($streaming){$response->assertOk();$out=$response->streamedContent();$this->assertStringContainsString('event: error',$out);$this->assertStringNotContainsString('event: complete',$out);}
            else $response->assertUnprocessable();
            $message=CompanionMessage::where('user_id',$u->id)->first();
            $this->assertSame('failed',$message->response_status);
            $this->assertStringContainsString('token limit',$message->response_error);
            $this->assertSame($text,$message->response_partial);
            $this->assertSame(0,CompanionMessage::where('user_id',$u->id)->where('role','assistant')->count());
            $this->assertSame(500,LlmRequest::where('user_id',$u->id)->first()->completion_tokens);
            $this->assertSame(2000,$u->fresh()->llm_spent);
            Http::assertSentCount(1);
        }
    }
    public function test_context_filtering_preserves_the_last_ten_messages_verbatim_without_extra_ai_calls(): void {
        $user=$this->userAndProvider('Done.');
        $story=Story::create(['user_id'=>$user->id,'title'=>'History','premise'=>'Keep wording']);
        $expected=[];
        for($i=0;$i<12;$i++){
            $message=['role'=>$i%2?'assistant':'user','content'=>"Message $i — exact text\n```json\n{\"value\":$i}\n```"];
            $story->messages()->create($message+['created_at'=>now()->subSeconds(20-$i)]);
            if($i>=2)$expected[]=$message;
        }
        $this->actingAs($user)->postJson(route('chat.store',$story),$this->payload())->assertOk();
        Http::assertSent(fn($request)=>array_slice($request['messages'],2,10)===$expected);
        Http::assertSentCount(1);
    }
    public function test_chat_rejects_model_attempt_to_edit_another_scene_even_with_forged_scope(): void {
        $a=(string)Str::uuid();$b=(string)Str::uuid();
        $user=$this->userAndProvider('Placeholder');
        $story=Story::create(['user_id'=>$user->id,'title'=>'Scoped','premise'=>'Context']);
        $page=$story->pages()->create(['position'=>1,'title'=>'Rooms','visual_document'=>['visuals'=>[
            ['id'=>$a,'kind'=>'scene','name'=>'Porch','hotspots'=>[]],['id'=>$b,'kind'=>'scene','name'=>'Hall','hotspots'=>[]],
        ]]]);
        $proposal=['changes'=>[['scope'=>'visual','page_id'=>$page->id,'visual_id'=>$b,'fields'=>['description'=>'Changed']]],'_chat_scope'=>['page_id'=>$page->id,'visual_id'=>$b]];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/chat/completions'=>Http::response(['usage'=>['prompt_tokens'=>1000,'completion_tokens'=>500],'choices'=>[['message'=>['content'=>'```json '.json_encode($proposal).' ```']]]])]);
        $response=$this->actingAs($user)->postJson(route('chat.store',$story),$this->payload()+['page_id'=>$page->id,'active_tab'=>'visuals','visual_id'=>$a])->assertOk();
        $response->assertJsonPath('message.proposal._chat_scope.visual_id',$a)->assertJsonCount(0,'message.proposal._review.items');
        $this->assertStringContainsString('Open the scene',$response->json('message.proposal._review.error'));
    }
    public function test_large_context_requires_confirmation_before_any_message_or_charge_and_can_continue(): void {
        $user=$this->userAndProvider('Confirmed response.');
        $models=Cache::get('openrouter.models');$models[0]['context_length']=1000000;Cache::put('openrouter.models',$models,600);
        $story=Story::create(['user_id'=>$user->id,'title'=>'Large','premise'=>'Context']);
        for($i=0;$i<10;$i++)$story->messages()->create(['role'=>$i%2?'assistant':'user','content'=>str_repeat('Long context ',2300)]);
        $payload=$this->payload();
        $warning=$this->actingAs($user)->postJson(route('chat.store',$story),$payload)->assertStatus(409)->assertJsonPath('code','context_confirmation_required');
        $this->assertGreaterThan(250000,$warning->json('context_bytes'));
        $this->assertSame(10,$story->messages()->count());
        $this->assertSame(0,LlmRequest::count());Http::assertNothingSent();
        $this->postJson(route('chat.store',$story),$payload+['allow_large_context'=>true])->assertOk();
        $this->assertSame(12,$story->messages()->count());
        $this->assertSame(1,LlmRequest::count());Http::assertSentCount(1);
    }
    public function test_chat_receives_character_profiles_and_preserves_selected_character_views(): void {
        $user=$this->userAndProvider('Character ready.');
        $story=Story::create(['user_id'=>$user->id,'title'=>'Cast','premise'=>'Meet Mira']);
        $page=$story->pages()->create(['position'=>1,'title'=>'Arrival']);
        $asset=$story->assets()->create(['name'=>'Mira profile','path'=>'mira.png','mime'=>'image/png','bytes'=>100,'role'=>'character']);
        \App\Models\StoryCharacter::create(['id'=>(string)Str::uuid(),'story_id'=>$story->id,'name'=>'Mira','description'=>'Silver braid and green eyes','views'=>[['label'=>'Profile','asset_id'=>$asset->id]]]);
        $payload=array_merge($this->payload(),['page_id'=>$page->id,'active_tab'=>'images','image_draft'=>['prompt'=>'Mira in the hall','references'=>[$asset->id]]]);
        $this->actingAs($user)->postJson(route('chat.store',$story),$payload)->assertOk();
        Http::assertSent(function($request) use($asset){
            $messages=$request['messages'];
            $context=json_decode(explode("\nActive tab:",substr($messages[1]['content'],strlen("Current project data:\n")))[0],true);
            return ($context['characters'][0]['name']??null)==='Mira' && ($context['characters'][0]['views'][0]['asset_id']??null)===$asset->id && ($context['current_image_draft']['references']??[])===[$asset->id] && str_contains($messages[0]['content'],'Multiple views of a character depict ONE individual');
        });
    }
    public function test_image_prompt_proposal_is_bound_to_the_selected_visual_without_saving_it(): void {
        $u=$this->userAndProvider('Prompt draft. ```json {"pages":[{"position":1,"scene_prompt":"Remove the note from the porch."}]} ```');
        $s=Story::create(['user_id'=>$u->id,'title'=>'House','premise'=>'Find a key']);$id=(string)Str::uuid();
        $p=$s->pages()->create(['position'=>1,'title'=>'Porch','visual_document'=>['visuals'=>[['id'=>$id,'name'=>'Porch edit','prompt'=>'Original image prompt']]]]);
        $this->actingAs($u)->postJson(route('chat.store',$s),array_merge($this->payload(),['page_id'=>$p->id,'image_visual_id'=>$id]))
            ->assertOk()->assertJsonPath('message.proposal._image.id',$id)->assertJsonPath('message.proposal._image.revision',1);
        $this->assertSame('Original image prompt',$p->fresh()->visual_document['visuals'][0]['prompt']);
        Http::assertSent(fn($r)=>str_contains(json_encode($r['messages']),'Original image prompt'));
        $this->postJson(route('chat.store',$s),array_merge($this->payload(),['page_id'=>$p->id,'image_visual_id'=>(string)Str::uuid()]))->assertUnprocessable();
        Http::assertSentCount(1);
    }
    public function test_interaction_proposal_uses_selected_area_context_and_is_revision_bound(): void {
        $u=$this->userAndProvider('Envelope draft. ```json {"interaction":{"description":"A sealed envelope waits by the door.","action":"inspect","object":{"name":"Envelope letter","prompt":"An opened envelope with a readable clue."}}} ```');
        $s=Story::create(['user_id'=>$u->id,'title'=>'House','premise'=>'Find a key']);$visual=(string)Str::uuid();$area=(string)Str::uuid();
        $p=$s->pages()->create(['position'=>1,'title'=>'Porch','visual_document'=>['visuals'=>[['id'=>$visual,'kind'=>'scene','name'=>'Porch','hotspots'=>[['id'=>$area,'label'=>'Envelope','description'=>'Old description']]]]]]);
        $s->pages()->create(['position'=>2,'title'=>'Other page context','visual_document'=>['visuals'=>[['video_prompt'=>'Rain on the hallway window']]],'interaction_plan'=>'Use the key']);
        $payload=array_merge($this->payload(),['page_id'=>$p->id,'active_tab'=>'visuals','visual_id'=>$visual,'hotspot_id'=>$area]);
        $this->actingAs($u)->postJson(route('chat.store',$s),$payload)->assertOk()
            ->assertJsonPath('message.proposal._interaction.hotspot_id',$area)->assertJsonPath('message.proposal._interaction.revision',1)
            ->assertJsonPath('message.proposal.interaction.object.name','Envelope letter');
        $this->assertSame('Old description',$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['description']);
        Http::assertSent(fn($r)=>str_contains(json_encode($r['messages']),'selection') && str_contains(json_encode($r['messages']),'Envelope') && !str_contains(json_encode($r['messages']),'Rain on the hallway window') && str_contains(json_encode($r['messages']),'Use the key'));
        $payload['hotspot_id']=(string)Str::uuid();$payload['request_key']=(string)Str::uuid();
        $this->postJson(route('chat.store',$s),$payload)->assertUnprocessable();Http::assertSentCount(1);
    }
    public function test_scene_image_is_opt_in_private_and_encoded_only_in_current_request(): void {
        $u=$this->userAndProvider('I can see the scene.');
        $catalog=Cache::get('openrouter.models');$catalog[0]['architecture']['input_modalities']=['text','image'];Cache::put('openrouter.models',$catalog,600);
        \Illuminate\Support\Facades\Storage::fake('local');
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jZ3sAAAAASUVORK5CYII=');
        \Illuminate\Support\Facades\Storage::disk('local')->put('scene.png',$bytes);
        $s=Story::create(['user_id'=>$u->id,'title'=>'House','premise'=>'Look']);
        $a=$s->assets()->create(['name'=>'Scene','path'=>'scene.png','mime'=>'image/png','bytes'=>strlen($bytes),'role'=>'scene']);$id=(string)Str::uuid();
        $p=$s->pages()->create(['position'=>1,'title'=>'Porch','visual_document'=>['visuals'=>[['id'=>$id,'kind'=>'scene','name'=>'Porch','asset_id'=>$a->id,'hotspots'=>[]]]]]);
        $payload=array_merge($this->payload(),['page_id'=>$p->id,'active_tab'=>'visuals','visual_id'=>$id,'attachment_ids'=>[$a->id]]);
        $this->actingAs($u)->postJson(route('chat.store',$s),$payload)->assertOk();
        Http::assertSent(function($r)use($bytes){$last=collect($r['messages'])->last();return $last['content'][0]['text']==='Plan a mystery' && $last['content'][1]['image_url']['url']==='data:image/png;base64,'.base64_encode($bytes);});
        $this->assertSame('Plan a mystery',$s->messages()->where('role','user')->first()->content);
        $this->assertSame('[redacted]',collect(LlmRequest::first()->request_content['messages'])->last()['content'][1]['image_url']['url']);
        $payload['attachment_ids']=[];$payload['request_key']=(string)Str::uuid();$this->postJson(route('chat.store',$s),$payload)->assertOk();
        $this->assertIsString(collect(LlmRequest::latest('id')->first()->request_content['messages'])->last()['content']);
        $payload['attachment_ids']=[$a->id];$payload['active_tab']='page';$payload['request_key']=(string)Str::uuid();$this->postJson(route('chat.store',$s),$payload)->assertOk();
        $payload['active_tab']='visuals';$catalog[0]['architecture']['input_modalities']=['text'];Cache::put('openrouter.models',$catalog,600);
        $this->postJson(route('chat.store',$s),$payload)->assertUnprocessable();Http::assertSentCount(3);
        $this->actingAs(User::factory()->create())->postJson(route('chat.store',$s),$payload)->assertNotFound();
    }
    public function test_explicit_chat_images_attach_multiple_and_ignore_legacy_automatic_selection(): void {
        $user=$this->userAndProvider('I see the selected image.');
        $catalog=Cache::get('openrouter.models');$catalog[0]['architecture']['input_modalities']=['text','image'];Cache::put('openrouter.models',$catalog,600);
        \Illuminate\Support\Facades\Storage::fake('local');
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jZ3sAAAAASUVORK5CYII=');
        \Illuminate\Support\Facades\Storage::disk('local')->put('selected.png',$bytes);
        $story=Story::create(['user_id'=>$user->id,'title'=>'House','premise'=>'Explore']);
        $page=$story->pages()->create(['position'=>1,'title'=>'Hall']);
        $asset=$story->assets()->create(['name'=>'Door','path'=>'selected.png','mime'=>'image/png','bytes'=>strlen($bytes)]);
        $job=app(\App\Services\ImageDrafts::class)->save($story,$page,['name'=>'Door','prompt'=>'A wooden door']);
        $job->update(['status'=>'completed','asset_ids'=>[$asset->id]]);
        $second=$asset->replicate();$second->name='Second image';$second->save();
        $payload=$this->payload()+['active_tab'=>'images','attachment_ids'=>[$asset->id,$second->id]];
        $this->actingAs($user)->postJson(route('chat.store',$story),$payload)->assertOk();
        Http::assertSent(fn($request)=>count(collect($request['messages'])->last()['content'])===3 && collect($request['messages'])->last()['content'][1]['image_url']['url']==='data:image/png;base64,'.base64_encode($bytes));
        $other=Story::create(['user_id'=>$user->id,'title'=>'Other','premise'=>'Other']);
        $this->postJson(route('chat.store',$other),$this->payload()+['attachment_ids'=>[$asset->id]])->assertUnprocessable();
        $legacy=$this->payload()+['active_tab'=>'images','selected_image_job_id'=>$job->id,'include_scene_image'=>true,'reference_ids'=>[$asset->id]];
        $this->postJson(route('chat.store',$story),$legacy)->assertOk();
        $this->assertIsString(collect(LlmRequest::latest('id')->first()->request_content['messages'])->last()['content']);
        Http::assertSentCount(2);
    }
    public function test_chat_can_propose_dialog_in_the_selected_scene_with_character_context():void {
        $character=(string)Str::uuid();$visual=(string)Str::uuid();
        $response='Proposed dialog. ```json '.json_encode(['changes'=>[['scope'=>'dialog','page_id'=>1,'visual_id'=>$visual,'fields'=>['frames'=>[['character_id'=>$character,'text'=>'Hello there.']]]]]]).' ```';
        $u=$this->userAndProvider($response);$s=Story::create(['user_id'=>$u->id,'title'=>'Talk','premise'=>'Meeting']);
        \App\Models\StoryCharacter::create(['id'=>$character,'story_id'=>$s->id,'name'=>'Mira','full_name'=>'Mira Dawn','views'=>[]]);
        $p=$s->pages()->create(['id'=>1,'position'=>1,'title'=>'Meeting','visual_document'=>['visuals'=>[['id'=>$visual,'name'=>'Talk','kind'=>'scene','scene_type'=>'dialog','hotspots'=>[],'dialog_frames'=>[]]]]]);
        $this->actingAs($u)->postJson(route('chat.store',$s),array_merge($this->payload(),['message'=>'Add a dialog line','page_id'=>$p->id,'visual_id'=>$visual,'active_tab'=>'visuals']))->assertOk()->assertJsonPath('message.proposal._review.items.0.scope','dialog')->assertJsonPath('message.proposal._review.items.0.preview_after.0.speaker','Mira');
        Http::assertSent(fn($r)=>str_contains($r['messages'][0]['content'],'DIALOG SCENES:') && str_contains(json_encode($r['messages']),'Mira Dawn'));
        $this->assertSame([],$p->fresh()->visual_document['visuals'][0]['dialog_frames']);
    }

    private function userAndProvider(string $content): User {
        config(['story.openrouter_providers'=>['test','openai'], 'story.openrouter_key'=>'test-key']);
        Cache::put('openrouter.models',[['id'=>'test/model','name'=>'Test','context_length'=>100000,'architecture'=>['output_modalities'=>['text']],'pricing'=>['prompt'=>'0.000001','completion'=>'0.000002']]],600);
        Http::fake(['*/chat/completions'=>Http::response(['id'=>'gen-demo','usage'=>['cost'=>0,'prompt_tokens'=>1000,'completion_tokens'=>500],'choices'=>[['message'=>['content'=>$content]]]])]);
        return User::factory()->create();
    }
    private function payload(): array { return ['message'=>'Plan a mystery','model'=>'test/model','request_key'=>(string)Str::uuid()]; }
    public function test_dashboard_proposal_is_private_billed_and_does_not_create_a_story(): void {
        $u=$this->userAndProvider('Try this. ```json {"form":{"title":"The Lantern","premise":"Find the light","genre":"Mystery","page_count":3}} ```');
        $data=$this->payload();
        $this->actingAs($u)->postJson(route('companion.store'),$data)->assertOk()->assertJsonPath('message.proposal.form.title','The Lantern');
        $this->assertDatabaseCount('stories',0);
        $this->assertSame(2000,$u->fresh()->llm_spent);
        $this->assertNull(LlmRequest::first()->story_id);
        $this->assertSame('Plan a mystery',collect(LlmRequest::first()->request_content['messages'])->last()['content']);
        $this->assertStringContainsString('The Lantern',LlmRequest::first()->response_content['body']['choices'][0]['message']['content']);
        $this->postJson(route('companion.store'),$data)->assertUnprocessable();
        Http::assertSentCount(1);
        $this->getJson(route('companion.history'))->assertJsonCount(2,'messages');
        $this->actingAs(User::factory()->create())->getJson(route('companion.history'))->assertJsonCount(0,'messages');
    }
    public function test_unsafe_form_fields_are_not_exposed_as_a_proposal(): void {
        $u=$this->userAndProvider('```json {"form":{"title":"Test","openrouter_key":"bad"}} ```');
        $this->actingAs($u)->postJson(route('companion.store'),$this->payload())->assertOk()->assertJsonPath('message.proposal',null);
        $this->assertNull($u->fresh()->openrouter_key);
    }
    public function test_exhausted_account_companion_does_not_call_provider(): void {
        $u=$this->userAndProvider('Hi');$u->forceFill(['llm_spent'=>5000000])->save();
        $this->actingAs($u)->postJson(route('companion.store'),$this->payload())->assertUnprocessable();
        Http::assertNothingSent();
    }
    public function test_companion_requires_authentication(): void {
        $this->getJson(route('companion.history'))->assertUnauthorized();
        $this->postJson(route('companion.store'),$this->payload())->assertUnauthorized();
    }
    public function test_shared_panel_and_draft_forms_render_without_direct_apply_buttons(): void {
        $u=User::factory()->create();
        foreach (['dashboard','profile.edit','ai.edit'] as $route) $this->actingAs($u)->get(route($route))->assertOk()->assertDontSee('Creative companion')->assertDontSee('studio-with-companion');
        $story=Story::create(['user_id'=>$u->id,'title'=>'Draft','premise'=>'An idea']);
        $story->pages()->create(['position'=>1,'title'=>'Opening']);
        $this->get(route('stories.edit',$story))->assertOk()->assertSee('Creative companion')->assertSee('page-document-columns',false)->assertDontSee('Apply proposed changes');
        $this->get(route('dashboard'))->assertSee('0 / 1 page plans complete');
    }
    public function test_story_chat_returns_suggestion_without_saving_page(): void {
        $u=$this->userAndProvider('```json {"bible":"A revised world"} ```');
        $story=Story::create(['user_id'=>$u->id,'title'=>'Draft','premise'=>'An idea']);
        $this->actingAs($u)->postJson(route('chat.store',$story),$this->payload())->assertOk()->assertJsonPath('message.proposal.bible','A revised world');
        $this->assertNull($story->fresh()->bible);
        $this->assertSame(1,$story->fresh()->revision);
    }
    public function test_story_detail_proposal_is_returned_without_saving_premise(): void {
        $u=$this->userAndProvider('Formatted premise. ```json {"story":{"premise":"PAGE 1\\nA mystery."}} ```');
        $story=Story::create(['user_id'=>$u->id,'title'=>'Draft','premise'=>'Original']);
        $this->actingAs($u)->postJson(route('chat.store',$story),$this->payload())->assertOk()->assertJsonPath('message.proposal.story.premise',"PAGE 1\nA mystery.");
        $this->assertSame('Original',$story->fresh()->premise);
    }
    public function test_autosave_returns_revision_and_rejects_stale_writes(): void {
        $u=User::factory()->create();
        $story=Story::create(['user_id'=>$u->id,'title'=>'Draft','premise'=>'Original']);
        $page=$story->pages()->create(['position'=>1,'title'=>'Opening']);
        $this->actingAs($u)->putJson(route('pages.update',[$story,$page]),['revision'=>1,'title'=>'Edited'])->assertOk()->assertJsonPath('revision',2);
        $this->putJson(route('stories.update',$story),['revision'=>2,'title'=>'Story','premise'=>'Updated','genre'=>'Mystery','language'=>'English'])->assertOk()->assertJsonPath('revision',3);
        $this->putJson(route('pages.update',[$story,$page]),['revision'=>1,'title'=>'Stale'])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame('Edited',$page->fresh()->title);
        $this->get(route('stories.edit',$story))->assertDontSee('Save page')->assertDontSee('Save story bible')->assertSee('Changes save automatically.');
    }
    public function test_streamed_response_persists_proposal_and_bills_final_token_usage(): void {
        $u=$this->userAndProvider('');$story=Story::create(['user_id'=>$u->id,'title'=>'Draft','premise'=>'Original']);
        $text='Here is a change. ```json {"changes":[{"scope":"story","fields":{"premise":"Updated"}}]} ```';
        $wire=": OPENROUTER PROCESSING\n\n";
        foreach(str_split($text,7) as $piece)$wire.='data: '.json_encode(['id'=>'stream-id','choices'=>[['delta'=>['content'=>$piece]]]])."\n\n";
        $wire.='data: '.json_encode(['choices'=>[],'usage'=>['cost'=>0,'prompt_tokens'=>1000,'completion_tokens'=>500]])."\n\ndata: [DONE]\n\n";
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/chat/completions'=>Http::response($wire,200,['Content-Type'=>'text/event-stream'])]);
        $response=$this->actingAs($u)->postJson(route('chat.store',$story),$this->payload()+['stream'=>true])->assertOk()->assertHeader('Content-Type','text/event-stream; charset=UTF-8');
        $this->getJson(route('chat.history',$story))->assertOk()->assertJsonCount(1,'pending')->assertJsonPath('messages.0.response_status','running');
        $stream=$response->streamedContent();$this->assertStringContainsString('event: delta',$stream);$this->assertStringContainsString('event: complete',$stream);
        $this->getJson(route('chat.history',$story))->assertOk()->assertJsonCount(0,'pending')->assertJsonCount(2,'messages')->assertJsonPath('messages.0.response_status','completed');
        $answer=$story->messages()->where('role','assistant')->first();$this->assertSame($text,$answer->content);$this->assertSame('Updated',$answer->proposal['_review']['items'][0]['after']);
        $this->assertSame('Original',$story->fresh()->premise);$this->assertSame(2000,$u->fresh()->llm_spent);$this->assertSame('completed',LlmRequest::first()->status);
        Http::assertSent(fn($r)=>$r['stream']===true && $r['stream_options']['include_usage']===true);Http::assertSentCount(1);
    }
    public function test_interrupted_stream_has_no_actionable_assistant_message_or_retry(): void {
        $u=$this->userAndProvider('');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/chat/completions'=>Http::response('data: {"choices":[{"delta":{"content":"Partial reply"}}]}'."\n\n",200,['Content-Type'=>'text/event-stream'])]);
        $response=$this->actingAs($u)->postJson(route('companion.store'),$this->payload()+['stream'=>true])->assertOk();
        $stream=$response->streamedContent();$this->assertStringContainsString('event: error',$stream);$this->assertStringNotContainsString('event: complete',$stream);
        $this->getJson(route('companion.history'))->assertJsonCount(0,'pending')->assertJsonPath('messages.0.response_status','failed');
        $this->assertSame(0,CompanionMessage::where('role','assistant')->count());$this->assertSame('uncertain',LlmRequest::first()->status);Http::assertSentCount(1);
    }
    public function test_history_recovers_partial_reply_and_reports_stale_requests_without_retrying(): void {
        Http::fake();
        $user=User::factory()->create();
        $story=Story::create(['user_id'=>$user->id,'title'=>'Draft','premise'=>'Original']);
        $message=$story->messages()->create(['role'=>'user','content'=>'Help','response_status'=>'running','response_partial'=>'Working']);
        $this->actingAs($user)->getJson(route('chat.history',$story))->assertOk()->assertJsonPath('pending.0.content','Working');
        $this->travel(6)->minutes();
        $this->getJson(route('chat.history',$story))->assertJsonCount(0,'pending')->assertJsonPath('messages.0.response_status','failed');
        $this->assertNotEmpty($message->fresh()->response_error);
        $this->actingAs(User::factory()->create())->getJson(route('chat.history',$story))->assertNotFound();
        Http::assertNothingSent();
    }
}
