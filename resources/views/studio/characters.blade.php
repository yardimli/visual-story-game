<section
    x-data="characterLibrary(@js(['url' => route('characters.index', $story), 'speechUrl' => url('/stories/' . $story->id . '/audio/voices'), 'uploadUrl' => route('assets.store', $story), 'pageId' => $page->id, 'model' => $story->image_model]))"
    class="space-y-5"
    @input.stop="changed($event)"
    @change.stop="changed($event)"
>
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="font-serif text-2xl">Characters</h2>
            <p class="text-sm text-stone-500">Original designs, appearance sets, and consistent reference images.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                class="btn-secondary"
                @click="load()"
                :disabled="loading || busy || dirty"
            >Refresh</button>
            <button
                type="button"
                class="btn-primary"
                x-show="!draft"
                @click="createCharacter()"
                :disabled="busy || loading"
            >Create character</button>
            <button
                type="button"
                class="btn-primary"
                x-show="draft"
                @click="newSet()"
                :disabled="busy || draft?.sets.length >= 20"
            >Create new set</button>
            <button
                type="button"
                class="btn-secondary"
                x-show="draft"
                @click="save()"
                :disabled="busy || !dirty"
                x-text="busy?'Working…':'Save character'"
            ></button>
        </div>
    </header>
    <p
        x-show="error"
        x-text="error"
        role="alert"
        class="text-sm text-red-600"
    ></p>
    <div
        x-show="!draft"
        class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
    >
        <template
            x-for="character in characters"
            :key="character.id"
        >
            <button
                type="button"
                class="overflow-hidden rounded-xl border bg-white text-left dark:bg-stone-900"
                @click="openCharacter(character)"
            >
                <img
                    x-show="character.thumbnail"
                    :src="character.thumbnail ? $thumbnail(character.thumbnail) : ''"
                    :alt="character.name"
                    class="aspect-square w-full object-cover object-top hover:object-contain"
                    loading="lazy"
                >
                <div
                    x-show="!character.thumbnail"
                    class="grid aspect-square place-items-center bg-stone-100 text-sm text-stone-500 dark:bg-stone-800"
                >Original not rendered</div>
                <div class="p-4">
                    <h3
                        class="font-semibold"
                        x-text="character.name"
                    ></h3>
                    <p
                        class="text-xs text-stone-500"
                        x-text="character.sets.length+' appearance set(s)'"
                    ></p>
                </div>
            </button>
        </template>
        <p
            x-show="!loading && !characters.length"
            class="col-span-full text-sm"
        >Create a character to start with an original image and 25 ready-to-edit reference prompts.</p>
    </div>
    <template x-if="draft">
        <div class="space-y-5">
            <nav
                aria-label="Character navigation"
                class="flex flex-wrap items-center gap-2 text-sm"
            >
                <button
                    type="button"
                    class="underline"
                    @click="overview()"
                    :disabled="busy"
                >All characters</button><span>/</span>
                <button
                    type="button"
                    class="underline"
                    @click="showSets()"
                    :disabled="busy"
                    x-text="draft.name"
                ></button>
                <span
                    x-show="currentSet"
                    x-text="'/ '+(currentSet?.name || '')"
                ></span>
            </nav>
            <fieldset
                x-show="currentSet"
                :disabled="(busy && !saving)"
                class="space-y-4 rounded-xl border p-4"
            >
                <legend class="px-2 font-semibold">Original character</legend>
                <div class="grid gap-4 md:grid-cols-[240px_1fr]">
                    <div class="space-y-2">
                        <button
                            type="button"
                            x-show="draft.original?.url"
                            @click="$dispatch('vsg-image',{url:draft.original.url,name:draft.name})"
                            class="w-full"
                        ><img
                                :src="draft.original?.url ? $thumbnail(draft.original.url) : ''"
                                :alt="draft.name"
                                @load="recordImageRatio(draft.original, $el)"
                                class="h-auto w-full rounded-lg"
                            ></button>
                        <p
                            x-show="draft.original?.url && (draft.original.display_ratio || draft.original.rendered_ratio)"
                            class="text-xs text-stone-500"
                            x-text="'Aspect ratio: ' + (draft.original?.display_ratio || draft.original?.rendered_ratio || '')"
                        ></p>
                        <div
                            x-show="!draft.original?.url"
                            class="grid aspect-square place-items-center rounded-lg bg-stone-100 text-sm dark:bg-stone-800"
                        ><span x-text="pending(draft.original)?'Rendering original…':'Original not rendered'"></span>
                        </div>
                        <p
                            class="text-xs text-red-600"
                            x-show="draft.original?.error"
                            x-text="draft.original?.error"
                        ></p>
                    </div>
                    <div class="space-y-3">
                        <label class="field">Name (first / short name)<input
                                x-model="draft.name"
                                maxlength="160"
                            ></label>
                        <label class="field">Full name<input
                                x-model="draft.full_name"
                                maxlength="255"
                                placeholder="Optional; falls back to name"
                            ></label>
                        <fieldset class="space-y-3 rounded-xl border p-3">
                            <legend class="px-1 text-sm font-semibold">Default dialogue voice</legend>
                            <label class="field">Speech model<select
                                    x-model="draft.speech_model"
                                    @change="changeSpeechModel()"
                                >
                                    <option value="">Use story default</option>
                                    <template
                                        x-for="speechModel in speechModels"
                                        :key="speechModel.id"
                                    >
                                        <option
                                            :value="speechModel.id"
                                            x-text="speechModel.name || speechModel.id"
                                        ></option>
                                    </template>
                                </select></label>
                            <label
                                class="field"
                                x-show="draft.speech_model"
                            >Voice<select
                                    x-model="draft.speech_voice"
                                    @change="changed()"
                                    :disabled="!speechVoices.length"
                                >
                                    <template
                                        x-for="voice in speechVoices"
                                        :key="voice"
                                    >
                                        <option
                                            :value="voice"
                                            x-text="voice"
                                        ></option>
                                    </template>
                                </select></label>
                            <p class="text-xs text-stone-500">Used when creating this character's dialogue audio. You
                                can change it before generating.</p>
                            <p
                                x-show="speechError"
                                class="text-xs text-red-600"
                            ><span x-text="speechError"></span> <button
                                    type="button"
                                    class="underline"
                                    @click="loadSpeechModels()"
                                >Retry loading voices</button></p>
                        </fieldset>
                        <label class="field">Main character prompt
                            <textarea
                                x-model="draft.description"
                                rows="5"
                                maxlength="5000"
                            ></textarea>
                        </label>
                        <p class="text-xs text-stone-500">This prompt draws the original. Other references combine it
                            with the original image, the appearance-set modifier and the pose or expression prompt.</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="field flex-1">Image model<select
                            x-model="model"
                            @change="changeModel()"
                        >
                            <option value="">Select an image model</option><template
                                x-for="m in models"
                                :key="m.id"
                            >
                                <option
                                    :value="m.id"
                                    x-text="imageModelLabel(m)"
                                ></option>
                            </template>
                        </select></label>
                    <template
                        x-for="(values,key) in parameterOptions"
                        :key="key"
                    ><label class="field"><span x-text="key.replaceAll('_',' ')"></span><select
                                x-model="settings[key]"
                            >
                                <option value="">Provider default</option><template
                                    x-for="value in values"
                                    :key="value"
                                >
                                    <option
                                        :value="value"
                                        x-text="value"
                                    ></option>
                                </template>
                            </select></label></template>
                </div>
                <p class="text-xs text-stone-500">Only references you choose to render are submitted. Each render uses
                    the selected model and normal image-generation credits.</p>
            </fieldset>
            <div
                x-show="!currentSet"
                class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
            >
                <template
                    x-for="set in draft.sets"
                    :key="set.id"
                ><button
                        type="button"
                        class="space-y-2 rounded-xl border p-4 text-left"
                        @click="chooseSet(set)"
                    >
                        <img
                            x-show="set.views.some(v=>v.url)"
                            :src="set.views.find(v => v.url)?.url ? $thumbnail(set.views.find(v => v.url).url) : ''"
                            :alt="set.name"
                            class="h-40 w-full object-cover object-top hover:object-contain"
                        >
                        <h3
                            class="font-semibold"
                            x-text="set.name"
                        ></h3>
                        <p
                            class="line-clamp-3 text-sm text-stone-500"
                            x-text="set.modifier"
                        ></p>
                        <p
                            class="text-xs"
                            x-text="set.views.filter(v=>v.url).length+' / '+set.views.length+' references ready'"
                        ></p>
                    </button></template>
            </div>
            <template x-if="currentSet">
                <div class="space-y-5">

                    <dialog
                        x-ref="poseDialog"
                        class="w-full max-w-lg space-y-4 rounded-xl bg-white p-6 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
                    >
                        <h3 class="font-serif text-xl">Appearance set and additional poses</h3>
                        <fieldset
                            :disabled="(busy && !saving)"
                            class="space-y-3 rounded-xl border p-4"
                        >
                            <label class="field">Set name<input
                                    x-model="currentSet.name"
                                    maxlength="160"
                                ></label>
                            <label class="field">Appearance-set modifier
                                <textarea
                                    x-model="currentSet.modifier"
                                    maxlength="2000"
                                    rows="3"
                                ></textarea>
                            </label>
                            <p class="text-xs text-stone-500">Describe this set's age, clothing, hairstyle or
                                accessories.
                                These changes override conflicting details in the main prompt. The original image
                                remains
                                the shared identity reference.</p>
                        </fieldset>
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="btn-primary"
                                @click="addPose(); $refs.poseDialog.close()"
                                :disabled="busy || currentSet.views.length >= 96"
                            >Add pose or expression</button>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$refs.poseDialog.close()"
                            >Done</button>
                        </div>
                    </dialog>
                    <dialog
                        x-ref="originalDialog"
                        class="w-full max-w-lg space-y-4 rounded-xl bg-white p-6 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
                    >
                        <header class="flex items-center justify-between gap-3">
                            <h3 class="font-serif text-xl">Original character image</h3><button
                                type="button"
                                class="btn-secondary"
                                @click="$refs.originalDialog.close()"
                            >Close</button>
                        </header>
                        <label class="field">Aspect ratio<select
                                :value="ratioFor()"
                                @change="setRatio(null,$event.target.value)"
                                :disabled="!aspectRatios.length || busy || pending(draft.original)"
                            ><template
                                    x-for="ratio in aspectRatios.length ? aspectRatios : [ratioFor()]"
                                    :key="ratio"
                                >
                                    <option
                                        :value="ratio"
                                        x-text="ratio"
                                    ></option>
                                </template></select></label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="btn-primary"
                                @click="render()"
                                :disabled="pending(draft.original) || !model || !endpoints.length"
                                x-text="pending(draft.original)?'Rendering…':draft.original?.status==='failed'?'Retry original':'Render'"
                            ></button>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="assetSearch='';$refs.assetDialog.showModal()"
                                :disabled="pending(draft.original)"
                            >Choose original image</button>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$refs.originalUpload.click()"
                                :disabled="pending(draft.original)"
                            >Upload original</button>
                            <input
                                x-ref="originalUpload"
                                type="file"
                                class="hidden"
                                accept="image/png,image/jpeg,image/webp"
                                @change="uploadOriginal($event.target)"
                            >
                        </div>
                        <p
                            role="status"
                            x-show="uploadProgress"
                            class="flex items-center gap-2 text-xs"
                        ><span
                                x-show="busy"
                                class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-stone-400 border-t-transparent"
                            ></span><span x-text="uploadProgress"></span></p>
                    </dialog>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-serif text-xl">Reference images</h3>
                        <div class="flex gap-2"><button
                                type="button"
                                class="btn-secondary"
                                @click="$refs.poseDialog.showModal()"
                                :disabled="busy"
                            >Add pose or expression</button>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$refs.originalDialog.showModal()"
                                :disabled="busy"
                            >Render original</button>
                        </div>
                    </div>
                    <p
                        x-show="!draft.original?.asset_id"
                        class="text-sm text-amber-700"
                    >Render or choose the original character image first. No references are rendered automatically.</p>
                    <template
                        x-for="group in groups"
                        :key="group"
                    >
                        <section
                            class="space-y-3"
                            x-show="currentSet.views.some(v=>v.group===group)"
                        >
                            <h4
                                class="font-semibold"
                                x-text="group"
                            ></h4>
                            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><template
                                    x-for="view in currentSet.views.filter(v=>v.group===group)"
                                    :key="view.key"
                                >
                                    <article class="flex flex-col gap-3 rounded-xl border p-4">
                                        <h5
                                            class="font-semibold"
                                            x-text="view.label"
                                        ></h5>
                                        <button
                                            type="button"
                                            x-show="view.url"
                                            @click="$dispatch('vsg-image',{url:view.url,name:draft.name+' · '+currentSet.name+' · '+view.label})"
                                        ><img
                                                :src="view.url ? $thumbnail(view.url) : ''"
                                                :alt="view.label"
                                                @load="recordImageRatio(view, $el)"
                                                class="h-48 w-full rounded object-cover object-top hover:object-contain"
                                                loading="lazy"
                                            ></button>
                                        <div
                                            x-show="!view.url"
                                            class="grid h-48 place-items-center rounded bg-stone-100 text-sm dark:bg-stone-800"
                                        ><span
                                                x-show="pending(view)"
                                                class="inline-block h-6 w-6 animate-spin rounded-full border-2 border-stone-400 border-t-transparent"
                                            ></span><span
                                                x-text="pending(view)?'Rendering…':view.status==='failed'?'Render failed':'Not rendered'"
                                            ></span></div>
                                        <p
                                            x-show="view.url && (view.display_ratio || view.rendered_ratio)"
                                            class="text-xs text-stone-500"
                                            x-text="'Aspect ratio: ' + (view.display_ratio || view.rendered_ratio || '')"
                                        ></p>
                                        <div class="grid grid-cols-2 gap-2"><label class="field">Reference name<input
                                                    x-model="view.label"
                                                    maxlength="160"
                                                    :disabled="(busy && !saving) || pending(view)"
                                                ></label>
                                            <label class="field">Category<select
                                                    x-model="view.group"
                                                    :disabled="busy && !saving"
                                                ><template
                                                        x-for="category in groups"
                                                        :key="category"
                                                    >
                                                        <option
                                                            :value="category"
                                                            x-text="category"
                                                        ></option>
                                                    </template></select></label>
                                        </div>
                                        <label class="field">Pose / expression prompt
                                            <textarea
                                                x-model="view.prompt"
                                                rows="4"
                                                maxlength="2000"
                                                :disabled="(busy && !saving) || pending(view)"
                                            ></textarea>
                                        </label>
                                        <p
                                            class="text-xs text-red-600"
                                            x-show="view.error"
                                            x-text="view.error"
                                        ></p>
                                        <div class="mt-auto flex flex-wrap items-end gap-3">
                                            <label class="field">Aspect ratio<select
                                                    :value="ratioFor(view)"
                                                    @change="setRatio(view,$event.target.value)"
                                                    :disabled="!aspectRatios.length || busy || pending(view)"
                                                >
                                                    <template
                                                        x-for="ratio in aspectRatios.length ? aspectRatios : [ratioFor(view)]"
                                                        :key="ratio"
                                                    >
                                                        <option
                                                            :value="ratio"
                                                            x-text="ratio"
                                                        ></option>
                                                    </template>
                                                </select></label><button
                                                type="button"
                                                class="btn-secondary"
                                                @click="render(view)"
                                                :disabled="busy || pending(view) || !draft.original?.asset_id ||
                                                    !model || !endpoints.length"
                                                x-text="pending(view)?'Rendering…':view.status==='failed'?'Retry':view.url?'Render new version':'Render'"
                                            ></button><a
                                                x-show="view.image_url"
                                                :href="view.image_url"
                                                class="text-xs underline"
                                                @click.prevent="if(await flush())window.location.assign($el.href)"
                                            >Open in Images</a>
                                        </div>
                                    </article>
                                </template></div>
                        </section>
                    </template>
                </div>
            </template>
            <button
                type="button"
                class="text-sm text-red-600 underline"
                @click="remove()"
                x-show="draft.id"
                :disabled="busy"
            >Delete character</button>
        </div>
    </template>
    <dialog
        x-ref="setDialog"
        class="w-full max-w-lg rounded-xl bg-white p-6 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
    >
        <h3 class="mb-4 font-serif text-xl">Create new set</h3>
        <label class="field">Set name<input
                x-model="newSetName"
                maxlength="160"
                @input.stop
            ></label>
        <label class="field mt-3">Appearance modifier
            <textarea
                x-model="newSetModifier"
                rows="5"
                maxlength="2000"
                @input.stop
            ></textarea>
        </label>
        <p class="mt-3 text-sm">Includes 5 turnaround views, 2 portraits, 6 expressions, and 12 action poses. No images
            will be rendered
            yet.</p>
        <div class="mt-4 flex gap-2"><button
                type="button"
                class="btn-primary"
                @click="addSet()"
                :disabled="!newSetName.trim() || !newSetModifier.trim()"
            >Create set</button><button
                type="button"
                class="btn-secondary"
                @click="$refs.setDialog.close()"
            >Cancel</button></div>
    </dialog>
    <dialog
        x-ref="assetDialog"
        class="reference-dialog rounded-xl bg-white p-5 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
    >
        <header class="flex items-center justify-between gap-3">
            <h3 class="font-serif text-xl">Choose original character image</h3><button
                type="button"
                class="btn-secondary"
                @click="$refs.assetDialog.close()"
            >Close</button>
        </header>
        <input
            class="my-3 w-full rounded border"
            x-model="assetSearch"
            placeholder="Search project images"
            aria-label="Search project images"
            @input.stop
        >
        <div class="grid max-h-[60vh] grid-cols-2 gap-3 overflow-y-auto sm:grid-cols-3"><template
                x-for="asset in assets.filter(a=>a.name.toLowerCase().includes(assetSearch.toLowerCase()))"
                :key="asset.id"
            ><button
                    type="button"
                    class="rounded border p-2"
                    @click="chooseOriginal(asset)"
                ><img
                        :src="$thumbnail(asset.url)"
                        :alt="asset.name"
                        loading="lazy"
                        class="h-36 w-full object-contain"
                    ><span
                        class="text-xs"
                        x-text="asset.name"
                    ></span></button></template></div>
    </dialog>
</section>
