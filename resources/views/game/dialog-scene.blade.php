<div
    class="dialog-scene-layout"
    :class="{ 'dialog-portrait-right': dialogPortraitPosition()==='right' }"
    x-data="animatedDescription({ persistent: true, autoSpeak: false })"
    x-effect="play(preview && !sceneTransition && !introVideo ? dialogFrame()?.text || '' : '', 'bottom', dialogKey())"
    x-show="preview && !sceneTransition && !introVideo && dialogFrame()"
    @description-complete.stop="dialogFrameCompleted($event.detail.key)"
    @resize.window="measure()"
    x-ref="box"
>
    <template x-if="dialogPortraitPosition()!=='none'">
        <div class="dialog-scene-portrait">
            <template x-if="dialogFrame()?.asset_id && asset(dialogFrame().asset_id)?.url">
                <img
                    :src="asset(dialogFrame().asset_id).url"
                    :alt="dialogSpeaker()"
                    class="h-full w-full object-cover object-top"
                >
            </template>
        </div>
    </template>
    <div
        class="dialog-scene-panel-wrap"
        :class="{ 'dialog-name-above': dialogNamePosition() === 'label' }"
    >
        <strong
            class="dialog-scene-name-label"
            x-show="dialogNamePosition()==='label'"
            x-text="dialogSpeaker()"
            :title="dialogSpeaker()"
        ></strong>
        <div
            class="description-text-panel dialog-scene-text"
            x-ref="textBox"
            :style="{ height: Math.max(90, height) + 'px' }"
            @click.stop="if(dialogHeld){nextDialogFrame()}else{holdDialogFrame();skipSpeech()}"
            @keydown.enter.prevent.stop="if(dialogHeld){nextDialogFrame()}else{holdDialogFrame();skipSpeech()}"
            @keydown.space.prevent.stop="if(dialogHeld){nextDialogFrame()}else{holdDialogFrame();skipSpeech()}"
            tabindex="0"
            role="region"
            aria-label="Character dialog. Reveal this line, then click again to continue."
        >
            <div
                class="dialog-content-scroll"
                x-ref="scroll"
            >
                <div x-ref="words">
                    <strong
                        class="mb-2 block"
                        x-show="dialogNamePosition()==='inside'"
                        x-text="dialogSpeaker()"
                    ></strong>
                    <template
                        x-for="(word,index) in words"
                        :key="signature + ':' + index"
                    ><span data-description-word><span
                                :class="{ 'description-typing-word': activeWord(index) }"
                                x-text="visibleWord(index)"
                            ></span><span
                                class="description-word-pending"
                                aria-hidden="true"
                                x-text="pendingWord(index)"
                            ></span></span></template>
                </div>
            </div>
            <button
                type="button"
                class="dialog-scene-forward"
                :aria-label="dialogHeld ? 'Next dialog' : 'Reveal dialog and stop audio'"
                :title="dialogHeld ? 'Next dialog' : 'Reveal dialog and stop audio'"
                @click.stop="if(dialogHeld){nextDialogFrame()}else{holdDialogFrame();skipSpeech()}"
            >&gt;&gt;</button>
        </div>
    </div>
</div>
