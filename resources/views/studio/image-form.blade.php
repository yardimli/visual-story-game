<div class="space-y-3">
    <label class="field">Image name<input
            type="text"
            x-model="generationName"
            @input="changed()"
            maxlength="160"
            :disabled="generating"
            :placeholder="comfy ? 'Leave blank to use the start of the prompt.' : 'Leave blank for AI naming.' "
        ></label>
    <label class="field">Image prompt
        <textarea
            x-model="visual.prompt"
            @input="changed()"
            maxlength="10000"
            placeholder="Describe the scene or changes to your selected references."
        ></textarea>
    </label>
    <label class="field">Image model<select
            x-model="model"
            @change="loadEndpoints();changed()"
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
    <template x-if="endpoint">
        <div class="flex flex-wrap gap-3"><template
                x-for="key in ['quality','resolution','aspect_ratio','background'].filter(k=>endpoint.supported_parameters?.[k]?.type==='enum')"
                :key="key"
            ><label class="field min-w-0 flex-1 basis-36"><span
                        class="capitalize"
                        x-text="key.replaceAll('_',' ')"
                    ></span><select
                        x-model="settings[key]"
                        @change="changed()"
                    >
                        <template x-if="!comfy"><option value="">Automatic</option></template><template
                            x-for="value in endpoint.supported_parameters[key].values"
                            :key="value"
                        >
                            <option
                                :value="value"
                                x-text="value"
                            ></option>
                        </template>
                    </select></label></template></div>
    </template>
    <template x-if="comfy">
        <div class="space-y-2 text-sm">
            <label class="flex items-center gap-2">
                <input type="checkbox" :checked="settings.enhancer !== 'off'"
                    @change="settings.enhancer = $event.target.checked ? 'on' : 'off'; changed()">
                Prompt enhancer
            </label>
            <p x-show="settings.resolution === '4K'">4K uses a 4096 px long edge and requires more GPU memory.</p>
            <p x-show="comfy?.id.startsWith('minimax_h3_image_') && settings.resolution !== '4K'">
                H3 works best at 4 MP or more. Try 2K square or 4K for other ratios.
            </p>
            <p x-show="!comfy?.edit">Text to image uses the prompt only.</p>
            <div x-show="comfy?.edit">
                <p>Select 1–4 images. The first is edited. Choosing another aspect ratio center-crops it.</p>
                <p x-show="comfy?.id === 'minimax_h3_image_edit'">Refer to images in the prompt as &lt;Picture 1&gt;, &lt;Picture 2&gt;, and so on.</p>
                <template x-for="(id, index) in references" :key="id">
                    <div class="flex items-center gap-2">
                        <span x-text="(index+1) + '. ' + (asset(id)?.name || 'Missing image')"></span>
                        <button type="button" class="underline" @click="references.splice(index,1); changed()">Remove</button>
                    </div>
                </template>
            </div>
        </div>
    </template>
    <p class="text-xs text-stone-500 dark:text-stone-400">For scene images, use 16:9 or match your video's aspect ratio to reduce cropping and framing changes between images and videos.</p>
</div>
