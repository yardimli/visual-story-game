<div class="flex flex-wrap items-center gap-2 pt-1"><button
        type="button"
        class="btn-secondary"
        @click="openReferences()"
        :disabled="!referenceLimit"
        x-text="'Reference images ('+references.filter(id=>!characterReferenceIds.includes(String(id))).length+')'"
    ></button>
    <button
        type="button"
        class="btn-secondary"
        @click="$busy($el, async () => (openCharacters()))"
        :disabled="!referenceLimit"
        x-text="'Characters ('+selectedCharacterViews+' views)'"
    ></button>
    <button
        type="button"
        class="btn-primary"
        @click="$busy($el, async () => (generate()))"
        :disabled="uploading || generating || (comfy?.edit && (!references.length || references.length > 4)) || !model || !endpoints.length || !visual?.prompt || halted"
        x-text="generating?(namingImage?'Naming image…':'Queueing…'):'Generate image'"
    ></button><button
        type="button"
        class="btn-secondary"
        @click="$busy($el, async () => (createNewImage()))"
        :disabled="generating"
    >Create new image</button>
</div>
