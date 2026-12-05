<section
    x-show="tab==='video'"
    x-cloak
    x-data="storyVideo(@js(route('videos.index', $story)), @js(route('assets.store', $story)))"
    class="space-y-5"
>
    <header class="flex flex-wrap items-center gap-3">
        <button
            type="button"
            class="btn-primary"
            @click="createVideo()"
            :disabled="busy"
        >Create video</button>
        <button
            type="button"
            class="btn-secondary"
            :disabled="busy || !jobs.some(j=>j.status==='draft' && !j.archived)"
            @click="$busy($el, async () => (queueAll()))"
        >Generate all pending</button>
        <button type="button" class="btn-secondary" x-show="archivedCount || showArchived" @click="showArchived = !showArchived" x-text="showArchived ? 'Hide archived videos' : 'Show archived videos (' + archivedCount + ')'"></button>
    </header>
    <p
        x-show="error"
        x-text="error"
        role="alert"
        class="rounded-lg border border-red-400 p-3 text-red-700"
    ></p>
    <p
        x-show="notice"
        x-text="notice"
        role="status"
        class="text-sm"
    ></p>
    <dialog
        x-ref="videoFormDialog"
        class="image-form-dialog dialog-panel rounded-2xl border bg-white p-6 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
        @cancel="if(busy)$event.preventDefault()"
    >
        <form
            x-ref="form"
            @submit.prevent="$busy($event.submitter, async () => (save(true)))"
            class="dialog-panel-form min-w-0"
        >
            <header class="flex items-center justify-between gap-3">
                <h3
                    class="font-serif text-xl"
                    x-text="editing?'Edit pending video':'Create video'"
                ></h3><button
                    type="button"
                    class="btn-secondary"
                    :disabled="busy"
                    @click="$refs.videoFormDialog.close()"
                >Close</button>
                <button type="button" class="btn-secondary" x-show="archivedCount || showArchived" @click="showArchived = !showArchived" x-text="showArchived ? 'Hide archived videos' : 'Show archived videos (' + archivedCount + ')'"></button>
    </header>
            <div class="dialog-scroll-body space-y-4">
                <p
                    x-show="error"
                    x-text="error"
                    role="alert"
                    class="text-sm text-red-700"
                ></p>
                <label class="field">Name<input
                        type="text"
                        x-model="form.name"
                        required
                        maxlength="160"
                    ></label>
                <label class="field">Video engine<select
                        x-model="form.engine"
                        @change="selectEngine()"
                        required
                    ><template
                            x-for="[id, engine] in Object.entries(engines)"
                            :key="id"
                        >
                            <option
                                :value="id"
                                x-text="engine.label"
                            ></option>
                        </template></select></label>
                <p class="text-sm" x-text="engines[form.engine]?.description"></p>
                <div class="grid grid-cols-2 gap-4">
                    <template
                        x-for="frame in ['first','last']"
                        :key="frame"
                    >
                        <div
                            x-show="frame==='first' || engines[form.engine]?.supports_last_frame"
                            class="min-w-0 space-y-2"
                        >
                            <div class="field"><span
                                    x-text="frame==='first'?'First frame':'Last frame (optional)'"></span>
                                <button
                                    type="button"
                                    class="btn-secondary w-full text-left"
                                    @click="framePicker=frame"
                                    x-text="asset(form[frame+'_asset_id'])?.name || (frame==='first'?'Choose image':'Choose image (optional)')"
                                ></button>
                                <button
                                    type="button"
                                    class="text-xs underline"
                                    x-show="frame==='last' && form.last_asset_id"
                                    @click="form.last_asset_id=''"
                                >Remove last frame</button>
                            </div>
                            <div class="relative" x-show="asset(form[frame+'_asset_id'])"><img
                                    loading="lazy"
                                    decoding="async"
                                    :src="$thumbnail(asset(form[frame + '_asset_id'])?.url)"
                                    :alt="frame + ' frame'"
                                    class="h-40 w-full object-contain"
                                ><button type="button" class="image-zoom-button" :aria-label="'Enlarge ' + frame + ' frame'" @click.stop="$dispatch('vsg-image',asset(form[frame+'_asset_id']))" title="Zoom image"><x-zoom-icon /></button></div>
                            <label class="field text-xs">Upload image<input
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    :disabled="busy"
                                    @change="upload($event,frame)"
                                ><p role="status" aria-live="polite" x-show="uploadProgress" class="flex items-center gap-2 text-sm">
                                    <span x-show="busy" class="inline-block h-4 w-4 animate-spin rounded-full border-2 border-stone-400 border-t-transparent" aria-hidden="true"></span>
                                    <span x-text="uploadProgress"></span>
                                </p></label>
                        </div>
                    </template>
                </div>
                <div x-show="engines[form.engine]?.max_references" class="space-y-3 rounded-lg border border-stone-300 p-3">
                    <h4 class="font-semibold">Reference images</h4>
                    <p class="text-sm">Use these for character appearance, objects, or style. First and last frames above control where the video starts and ends. Describe each reference in the prompt using its Picture tag. For several views of one character, say they show the same person.</p>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <template x-for="(id,index) in form.reference_asset_ids" :key="id">
                            <div class="space-y-2 rounded border border-stone-300 p-2">
                                <strong class="text-sm" x-text="'<Picture '+(index+1)+'>'"></strong>
                                <div class="relative"><img :src="$thumbnail(asset(id)?.url)" :alt="asset(id)?.name || 'Reference image'" class="h-28 w-full object-contain"><button type="button" class="image-zoom-button" :aria-label="'Enlarge reference '+(index+1)" @click.stop="$dispatch('vsg-image',asset(id))" title="Zoom image"><x-zoom-icon /></button></div>
                                <p class="text-xs" x-text="asset(id)?.name || 'Image unavailable'"></p>
                                <button type="button" class="text-xs underline" @click="form.reference_asset_ids.splice(index,1)">Remove</button>
                            </div>
                        </template>
                    </div>
                    <p class="text-xs" x-show="form.reference_asset_ids.length">Picture numbers follow this order. After removing an image, check any Picture tags in your prompt.</p>
                    <button type="button" class="btn-secondary" @click="framePicker='reference'" :disabled="form.reference_asset_ids.length >= (engines[form.engine]?.max_references || 0)">Add reference image</button>
                    <label class="field text-xs">Upload reference image<input type="file" accept="image/png,image/jpeg,image/webp" :disabled="busy || form.reference_asset_ids.length >= (engines[form.engine]?.max_references || 0)" @change="upload($event,'reference')"></label>
                    <p class="text-xs" x-text="form.reference_asset_ids.length+' / '+(engines[form.engine]?.max_references || 0)+' references'"></p>
                </div>
                <label class="field">Prompt
                    <textarea
                        x-model="form.prompt"
                        rows="5"
                        required
                        maxlength="10000"
                        placeholder="Describe the movement and what changes during this video."
                    ></textarea>
                </label>
                <div class="grid gap-3 sm:grid-cols-3">
                    <template
                        x-for="[key, parameter] in Object.entries(engines[form.engine]?.parameters || {})"
                        :key="form.engine + '-' + key"
                    >
                        <label class="field min-w-0"><span x-text="parameter.label"></span>
                            <template x-if="parameter.type==='select'"><select x-model="form.parameters[key]"><template
                                        x-for="[value,label] in Object.entries(parameter.options)"
                                        :key="value"
                                    >
                                        <option
                                            :value="value"
                                            x-text="label"
                                        ></option>
                                    </template></select></template>
                            <template x-if="parameter.type==='boolean'"><input
                                    type="checkbox"
                                    x-model="form.parameters[key]"
                                ></template>
                            <template x-if="parameter.type!=='select' && parameter.type!=='boolean'"><input
                                    type="number"
                                    x-model.number="form.parameters[key]"
                                    :min="parameter.min"
                                    :max="parameter.max"
                                    :step="parameter.step"
                                    required
                                ></template>
                            <small x-show="parameter.description" x-text="parameter.description" class="text-stone-500"></small>
                        </label>
                    </template>
                </div>
            </div>
            <footer class="dialog-actions flex flex-wrap gap-2"><button
                    class="btn-primary"
                    :disabled="busy"
                    x-text="busy?'Saving…':'Queue video'"
                ></button><button
                    type="button"
                    class="btn-secondary"
                    :disabled="busy"
                    @click="$busy($el, async () => (save(false)))"
                >Save pending draft</button><button
                    type="button"
                    x-show="editing"
                    class="btn-secondary"
                    @click="$refs.videoFormDialog.close()"
                >Cancel edit</button></footer>
        </form>
    </dialog>
    <div class="min-w-0 space-y-4">

        <p
            x-show="!visibleJobs.length"
            class="text-sm"
        >No videos yet. Create one here or ask the chat to prepare a video draft.</p>
        <div class="grid grid-cols-1 items-start gap-4 md:grid-cols-2">
            <template
                x-for="job in visibleJobs"
                :key="job.id"
            >
                <article class="space-y-3 rounded-xl border border-stone-300 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h4
                            class="font-semibold"
                            x-text="job.name"
                        ></h4><span
                            class="text-xs"
                            x-text="job.archived ? 'Archived · ' + status(job) : status(job)"
                        ></span>
                    </div>
                    <p
                        class="text-xs"
                        x-text="(engines[job.engine]?.label || job.engine)+' · '+Object.entries(job.parameters).map(([key,value])=>(engines[job.engine]?.parameters[key]?.label || key)+': '+value).join(' · ')"
                    ></p>
                    <div class="grid grid-cols-2 gap-3">
                        <template
                            x-for="frame in ['first','last']"
                            :key="frame"
                        >
                            <div
                                x-show="job[frame+'_frame_url']"
                                class="min-w-0"
                            >
                                <p
                                    class="mb-1 text-xs"
                                    x-text="frame==='first'?'First frame':'Last frame'"
                                ></p>
                                <div class="relative"><img
                                        :src="$thumbnail(job[frame + '_frame_url'])"
                                        :alt="frame + ' frame of ' + job.name"
                                        loading="lazy"
                                        class="h-32 w-full rounded-lg object-contain"
                                    ><button type="button" class="image-zoom-button" :aria-label="'Enlarge ' + frame + ' frame of ' + job.name" @click.stop="$dispatch('vsg-image',{url: job[frame+'_frame_url'], name: frame+' frame of '+job.name})" title="Zoom image"><x-zoom-icon /></button></div>
                            </div>
                        </template>
                    </div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3" x-show="job.reference_asset_ids?.length">
                        <template x-for="(id,index) in (job.reference_asset_ids || [])" :key="index">
                            <div class="min-w-0">
                                <p class="mb-1 text-xs" x-text="'Reference '+(index+1)+' · Picture '+(index+1)"></p>
                                <div class="relative" x-show="asset(id)?.url">
                                    <img :src="$thumbnail(asset(id)?.url)" :alt="asset(id)?.name || 'Reference '+(index+1)"
                                        loading="lazy" class="h-32 w-full rounded-lg object-contain">
                                    <button type="button" class="image-zoom-button" title="Zoom image"
                                        :aria-label="'Enlarge reference '+(index+1)+' of '+job.name"
                                        @click.stop="$dispatch('vsg-image',asset(id))"><x-zoom-icon /></button>
                                </div>
                                <p class="text-xs text-stone-500" x-show="!asset(id)?.url">Reference image unavailable</p>
                            </div>
                        </template>
                    </div>
                    <template x-if="job.url"><video
                            :src="job.url"
                            controls
                            preload="metadata"
                            class="w-full"
                        ></video></template>
                    <details x-data="{ promptOpen: false }" @toggle="promptOpen = $el.open">
                        <summary class="cursor-pointer text-sm underline underline-offset-2" x-text="promptOpen ? 'Collapse prompt' : 'Expand prompt'">Expand prompt</summary>
                        <p class="mt-3 whitespace-pre-wrap break-words text-sm" x-text="job.prompt"></p>
                    </details>
                    <div
                        x-show="!['draft','completed','failed','cancelled'].includes(job.status)"
                        class="flex items-center gap-3 text-sm"
                        role="status"
                    ><span
                            class="h-5 w-5 animate-spin rounded-full border-2 border-stone-400 border-t-transparent"></span><span
                            x-text="job.worker_offline?'Worker disconnected; waiting for it to resume.':status(job)"
                        ></span><span
                            x-show="job.progress>0"
                            x-text="job.progress+'%'"
                        ></span></div>
                    <p
                        x-show="job.started_at"
                        class="text-xs"
                    ><span x-text="'Started '+new Date(job.started_at).toLocaleString()"></span> · <span
                            x-text="elapsed(job)"
                        ></span></p>
                    <p
                        x-show="job.error || job.sync_error"
                        x-text="job.error || job.sync_error"
                        role="alert"
                        class="text-sm text-red-700"
                    ></p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            x-show="job.status==='draft' && !job.archived"
                            class="btn-primary"
                            :disabled="busy"
                            @click="edit(job)"
                            x-text="job.sync_error ? 'Retry sending' : 'Generate'"
                        ></button>
                        <button
                            type="button"
                            x-show="job.status==='draft' && !job.archived"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="edit(job)"
                        >Edit</button>
                        <button
                            type="button"
                            x-show="['completed','failed','cancelled'].includes(job.status)"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="edit(job,true)"
                        >Create another version</button>
                        <a
                            x-show="job.url"
                            :href="job.url"
                            download
                            class="btn-secondary"
                        >Download MP4</a>
                        <button
                            type="button"
                            x-show="['draft','completed','failed','cancelled'].includes(job.status)"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="$busy($el, async () => (remove(job)))"
                        >Delete</button>
                        <button type="button" class="btn-secondary" x-show="['draft','completed','failed','cancelled'].includes(job.status) && (job.archived || !job.in_use)" :disabled="busy" @click="archive(job)" x-text="job.archived ? 'Restore video' : 'Archive video'"></button>
                        <button type="button" class="btn" x-show="!['draft','completed','failed','cancelled','cancelling'].includes(job.status)" :disabled="busy" @click="cancel(job)">Cancel generation</button>
                    </div>
                </article>
            </template>
        </div>
    </div>
    <dialog
        x-effect="if(framePicker && !$el.open)$el.showModal();else if(!framePicker && $el.open)$el.close()"
        @close="framePicker=null"
        @click.self="framePicker=null"
        class="image-form-dialog rounded-2xl border bg-white p-0 text-stone-900 dark:bg-stone-900 dark:text-stone-100"
        role="dialog"
        aria-modal="true"
        aria-label="Choose video frame"
    >
        <div class="flex max-h-[85vh] w-full max-w-5xl flex-col rounded-xl bg-white p-5 dark:bg-stone-900">
            <header class="mb-4 flex flex-wrap items-center gap-3">
                <h3
                    class="font-serif text-xl"
                    x-text="framePicker==='reference'?'Choose reference image':(framePicker==='first'?'Choose first frame':'Choose last frame')"
                ></h3>
                <label class="field"><span class="sr-only">Image category</span><select
                        x-model="imageCategoryFilter"
                    >
                        <option value="">All categories</option>
                        <template
                            x-for="[key,name] in Object.entries(imageCategories)"
                            :key="key"
                        >
                            <option
                                :value="key"
                                x-text="name"
                            ></option>
                        </template>
                    </select></label>
                <button
                    type="button"
                    class="btn-secondary ml-auto"
                    @click="framePicker=null"
                >Close</button>
                <button type="button" class="btn-secondary" x-show="archivedCount || showArchived" @click="showArchived = !showArchived" x-text="showArchived ? 'Hide archived videos' : 'Show archived videos (' + archivedCount + ')'"></button>
    </header>
            <div class="min-h-0 overflow-y-auto">
                <p
                    x-show="!frameImages.length"
                    class="p-4 text-sm"
                >No images in this category.</p>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <template
                        x-for="image in frameImages"
                        :key="image.id"
                    >
                        <div class="relative">
                        <button
                            type="button"
                            @click="chooseFrame(image)"
                            class="w-full min-w-0 rounded-lg border border-stone-300 p-2 text-left"
                            :class="form[framePicker + '_asset_id'] == image.id ? 'ring-2 ring-amber-500' : ''"
                        >
                            <img
                                :src="$thumbnail(image.url)"
                                :alt="image.name"
                                loading="lazy"
                                class="h-40 w-full object-contain"
                            >
                            <span
                                class="mt-2 block break-words text-sm"
                                x-text="image.name"
                            ></span><span
                                class="mt-1 block text-xs"
                                x-show="image.composition"
                                x-text="image.composition?(image.composition.description || 'Combined: '+image.composition.sources.map(s=>s.name).join(' + ')):''"
                            ></span>
                        </button>
<button type="button" class="image-zoom-button" :aria-label="'Enlarge '+image.name" @click.stop="$dispatch('vsg-image',image)" title="Zoom image"><x-zoom-icon /></button>
</div>
                    </template>
                </div>
            </div>
        </div>
    </dialog>

</section>
