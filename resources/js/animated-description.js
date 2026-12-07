let activeDescription = null;

export function animatedDescription(options = {}) {
    return {
        independentScene: !!options.independentScene,
        wordByWord: !!options.wordByWord,
        widthPercent: 80,
        persistent: !!options.persistent,
        separateActions: !!options.separateActions,
        actionHeight: 0,
        autoSpeak: options.autoSpeak !== false,
        textClicked: false,
        instantHide: false,
        sizeObserver: null,
        hideAfterMs: null,
        speechTimer: null,
        speechAudio: null,
        init() {
            this.$nextTick?.(() => {
                if (typeof ResizeObserver === 'undefined' || !this.$refs?.words) return;
                this.sizeObserver = new ResizeObserver(() => {
                    if (this.visible) this.measure();
                });
                this.sizeObserver.observe(this.$refs.words);
                if (this.$refs.actions) this.sizeObserver.observe(this.$refs.actions);
            });
        },
        syncSceneSpace() {
            if (!this.independentScene) return;
            const stage = this.$refs?.box?.closest?.('.preview-stage');
            if (!stage) return;
            for (const side of ['top', 'bottom'])
                stage.style.setProperty(
                    '--scene-' + side + '-space',
                    this.visible && this.placement.split('_')[0] === side
                        ? this.height + this.actionHeight + 12 + 'px'
                        : '0px',
                );
        },
        completed: false,
        identity: null,
        signature: null,
        measured: false,
        words: [],
        letters: [],
        wordStarts: [],
        letterCount: 0,
        totalLetters: 0,
        visibleWord(index) {
            return (this.letters[index] || [])
                .slice(0, Math.max(0, this.letterCount - this.wordStarts[index]))
                .join('');
        },
        pendingWord(index) {
            return (this.letters[index] || []).slice(Math.max(0, this.letterCount - this.wordStarts[index])).join('');
        },
        activeWord(index) {
            return (
                !this.wordByWord &&
                !this.completed &&
                this.letterCount > this.wordStarts[index] &&
                (index === this.words.length - 1 || this.letterCount <= this.wordStarts[index + 1])
            );
        },
        setLetters(count) {
            this.letterCount = Math.min(count, this.totalLetters);
            this.count = this.wordStarts.filter(
                (start, i) => start + this.letters[i].length <= this.letterCount,
            ).length;
        },
        count: 0,
        visible: false,
        placement: 'top',
        height: 0,
        wordTimer: null,
        hideTimer: null,
        anchor: null,
        boundsWidth: 0,
        boundsHeight: 0,
        updateBounds() {
            const stage = this.$refs?.box?.closest?.('.preview-stage');
            if (stage) {
                this.boundsWidth = stage.clientWidth;
                this.boundsHeight = stage.clientHeight;
            }
        },
        get boxStyle() {
            const totalHeight = this.height + this.actionHeight;
            if (this.independentScene) {
                const [side, alignment = 'center'] = this.placement.split('_');
                const width = [100, 90, 80, 70, 60, 50, 40].includes(Number(this.widthPercent))
                    ? Number(this.widthPercent)
                    : 80;
                return {
                    height: totalHeight + 'px',
                    visibility: this.measured && this.visible ? 'visible' : 'hidden',
                    width: width + '%',
                    maxWidth: 'calc(100% - 24px)',
                    top: side === 'bottom' ? 'auto' : '12px',
                    bottom: side === 'bottom' ? '68px' : 'auto',
                    left: alignment === 'right' ? 'auto' : alignment === 'left' ? '12px' : '50%',
                    right: alignment === 'right' ? '12px' : 'auto',
                    transform: alignment === 'center' ? 'translateX(-50%)' : 'none',
                };
            }
            if (!this.anchor || !['area_top', 'area_bottom'].includes(this.placement))
                return {
                    height: totalHeight + 'px',
                    visibility: this.measured && this.visible ? 'visible' : 'hidden',
                };
            const b = areaDescriptionBounds(
                this.anchor,
                this.boundsWidth,
                this.boundsHeight,
                totalHeight,
                this.placement,
            );
            return {
                visibility: this.measured && this.visible ? 'visible' : 'hidden',
                left: b.left + 'px',
                right: 'auto',
                top: b.top + 'px',
                bottom: 'auto',
                width: b.width + 'px',
                height: b.height + 'px',
                maxHeight: this.boundsHeight + 'px',
            };
        },
        play(text, position = 'top', key = '', animate = true, area = null) {
            const signature = JSON.stringify([text, position, key, animate, area]);
            if (signature === this.signature) return;
            if (this.visible) this.dismiss();
            if (String(text || '').trim()) {
                if (activeDescription && activeDescription !== this) {
                    activeDescription.instantHide = true;
                    activeDescription.dismiss();
                }
                activeDescription = this;
            }
            this.signature = signature;
            this.textClicked = false;
            this.instantHide = false;
            this.identity = key;
            this.completed = false;
            this.stop();
            this.placement = [
                'bottom',
                'top_left',
                'top_right',
                'bottom_left',
                'bottom_right',
                'area_top',
                'area_bottom',
            ].includes(position)
                ? position
                : 'top';
            this.anchor = area;
            this.updateBounds();
            this.words = String(text || '').match(/\S+\s*/g) || [];
            const segmenter =
                typeof Intl.Segmenter === 'function'
                    ? new Intl.Segmenter(undefined, { granularity: 'grapheme' })
                    : null;
            this.letters = this.words.map((word) =>
                segmenter ? Array.from(segmenter.segment(word), (item) => item.segment) : Array.from(word),
            );
            this.totalLetters = 0;
            this.wordStarts = this.letters.map((letters) => {
                const start = this.totalLetters;
                this.totalLetters += letters.length;
                return start;
            });
            this.letterCount = 0;
            this.count = 0;
            this.height = 0;
            this.measured = false;
            this.visible = !!this.words.length;
            this.syncSceneSpace();
            if (!this.visible) return;
            if (this.autoSpeak)
                globalThis.window?.vsgPlayer?.soundPlayer?.speak(text, globalThis.window?.vsgPlayer?.audioSounds || []);
            this.watchSpeech();
            if (!animate) {
                this.reveal();
                return;
            }
            if (globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                this.reveal();
                return;
            }
            this.step();
        },
        step() {
            const audio = this.speechAudio;
            if (audio) {
                // Follow the playback clock so buffering, pauses and playback-rate
                // changes cannot make the text run ahead of the narration.
                const duration = Number(audio.duration);
                const progress =
                    Number.isFinite(duration) && duration > 0
                        ? Math.max(0, Math.min(1, (Number(audio.currentTime) || 0) / duration))
                        : 0;
                if (this.wordByWord) {
                    const count = Math.max(
                        this.count,
                        Math.min(this.words.length, 1 + Math.floor(progress * (this.words.length - 1))),
                    );
                    this.setLetters(this.wordStarts[count - 1] + this.letters[count - 1].length);
                } else this.setLetters(Math.max(this.letterCount, 1 + Math.floor(progress * (this.totalLetters - 1))));
            } else if (this.wordByWord) {
                const index = Math.min(this.count, this.words.length - 1);
                this.setLetters(this.wordStarts[index] + this.letters[index].length);
            } else {
                this.setLetters(this.letterCount + 1);
            }
            this.measure();
            if (this.count < this.words.length)
                this.wordTimer = setTimeout(() => this.step(), audio ? 16 : this.wordByWord ? 180 : 25);
            else this.scheduleHide();
        },
        measure() {
            this.$nextTick?.(() => {
                this.updateBounds();
                const content = this.$refs?.words;
                if (content) {
                    const panel = this.$refs.textBox || this.$refs.box;
                    const style = panel && globalThis.getComputedStyle?.(panel);
                    const inset = style
                        ? ['paddingTop', 'paddingBottom', 'borderTopWidth', 'borderBottomWidth'].reduce(
                              (sum, key) => sum + (parseFloat(style[key]) || 0),
                              0,
                          )
                        : 24;
                    this.actionHeight = this.separateActions ? this.$refs.actions?.offsetHeight || 0 : 0;
                    this.height = Math.min(
                        250,
                        this.boundsHeight ? Math.max(inset, this.boundsHeight - this.actionHeight) : 250,
                        content.scrollHeight + inset,
                    );
                    this.measured = true;
                    this.syncSceneSpace();
                    const box = this.$refs.scroll || this.$refs.textBox || this.$refs.box,
                        word =
                            content.querySelectorAll?.('[data-description-word]')[
                                Math.max(
                                    0,
                                    this.wordStarts.findLastIndex((start) => start < this.letterCount),
                                )
                            ];
                    if (box && word) {
                        const bottom =
                            word.getBoundingClientRect && box.getBoundingClientRect
                                ? word.getBoundingClientRect().bottom - box.getBoundingClientRect().top + box.scrollTop
                                : word.offsetTop + word.offsetHeight;
                        if (bottom > box.scrollTop + box.clientHeight - 12)
                            box.scrollTop = bottom - box.clientHeight + 12;
                    } else if (box && this.height < 250) box.scrollTop = 0;
                }
            });
        },
        watchSpeech() {
            const player = globalThis.window?.vsgPlayer;
            this.speechAudio = player?.soundPlayer?.speaking ? player.soundPlayer.channels?.voice : null;
            if (!this.speechAudio) return;
            const check = () => {
                if (!this.visible) return;
                const sound = globalThis.window?.vsgPlayer?.soundPlayer;
                if (!sound?.speaking || sound.channels?.voice !== this.speechAudio) {
                    this.speechAudio = null;
                    this.reveal();
                    if (!this.persistent) this.dismiss();
                    return;
                }
                this.speechTimer = setTimeout(check, 50);
            };
            this.speechTimer = setTimeout(check, 50);
        },
        scheduleHide() {
            if (!this.completed) {
                this.completed = true;
                this.$dispatch?.('description-complete', { key: this.identity });
            }
            clearTimeout(this.hideTimer);
            if (!this.speechAudio && !this.persistent) this.hideTimer = setTimeout(() => this.dismiss(), 10000);
        },
        clickFromArea(key) {
            if (this.visible && this.identity === key) {
                if (this.persistent) this.advanceOutside();
                else this.skipSpeech();
            }
        },
        advanceInventory() {
            this.advanceOutside();
            if (!this.visible) this.modal = null;
        },
        skipSpeech() {
            if (this.persistent) {
                clearTimeout(this.speechTimer);
                this.speechAudio = null;
                globalThis.window?.vsgPlayer?.soundPlayer?.channel('voice', null);
                this.reveal();
                globalThis.window?.vsgPlayer?.stopNarration?.();
                return;
            }
            if (
                this.textClicked ||
                (this.count >= this.words.length && !globalThis.window?.vsgPlayer?.narrationSpeaking)
            ) {
                this.instantHide = true;
                this.dismissClickedText();
                return;
            }
            this.textClicked = true;
            clearTimeout(this.speechTimer);
            this.speechAudio = null;
            globalThis.window?.vsgPlayer?.soundPlayer?.channel('voice', null);
            this.reveal();
            globalThis.window?.vsgPlayer?.stopNarration?.();
            clearTimeout(this.hideTimer);
            this.hideTimer = setTimeout(() => this.dismissClickedText(), this.hideAfterMs ?? 3000);
        },
        dismissClickedText() {
            this.dismiss();
        },
        dismissOutside(event) {
            if (!this.visible || this.$refs.box.contains(event.target)) return;
            // Hotspots retain their own reveal/interaction flow, including while audio is playing.
            if (event.target.closest('.preview-hotspot')) return;
            if (this.separateActions) {
                this.advanceOutside();
            } else if (!this.persistent) {
                this.advanceOutside();
            }
        },
        advanceOutside() {
            const player = globalThis.window?.vsgPlayer;
            if (this.count < this.words.length || player?.narrationSpeaking || player?.soundPlayer?.speaking) {
                clearTimeout(this.speechTimer);
                this.speechAudio = null;
                player?.soundPlayer?.channel('voice', null);
                this.reveal();
                player?.stopNarration?.();
                clearTimeout(this.hideTimer);
                return;
            }
            this.dismiss();
        },
        closeDialogue() {
            if (this.persistent) this.skipSpeech();
            this.dismiss();
        },
        reveal() {
            clearTimeout(this.wordTimer);
            this.letterCount = this.totalLetters;
            this.count = this.words.length;
            this.measure();
            this.scheduleHide();
        },
        dismiss() {
            const wasVisible = this.visible;
            const sound = globalThis.window?.vsgPlayer?.soundPlayer;
            if (this.speechAudio && sound?.channels?.voice === this.speechAudio) sound.channel?.('voice', null);
            if (activeDescription === this) activeDescription = null;
            this.pendingAction = null;
            this.clicked = false;
            this.visible = false;
            this.stop();
            this.syncSceneSpace();
            if (wasVisible) this.$dispatch?.('description-hidden', { key: this.identity });
        },
        stop() {
            clearTimeout(this.wordTimer);
            clearTimeout(this.hideTimer);
            clearTimeout(this.speechTimer);
            this.speechAudio = null;
        },
        destroy() {
            this.sizeObserver?.disconnect();
            this.dismiss();
        },
    };
}

// Preview-only hover text. Delays a clicked action until its current text finishes.
export function hoverDescription() {
    return {
        ...animatedDescription(),
        hoveredArea: null,
        areaPlacement: 'top',
        stageWidth: 0,
        stageHeight: 0,
        updateHoverBounds() {
            const stage = this.$refs?.box?.parentElement;
            if (stage) {
                this.stageWidth = stage.clientWidth;
                this.stageHeight = stage.clientHeight;
            }
        },
        measure() {
            animatedDescription().measure.call(this);
            this.$nextTick?.(() => this.updateHoverBounds());
        },
        get hoverBoxStyle() {
            if (!this.hoveredArea || !['area_top', 'area_bottom'].includes(this.areaPlacement))
                return {
                    height: this.height + 'px',
                    visibility: this.measured && !(this.instantHide && !this.visible) ? 'visible' : 'hidden',
                };
            const b = areaDescriptionBounds(
                this.hoveredArea,
                this.stageWidth,
                this.stageHeight,
                this.height,
                this.areaPlacement,
            );
            return {
                visibility: this.measured && !(this.instantHide && !this.visible) ? 'visible' : 'hidden',
                pointerEvents: 'auto',
                left: b.left + 'px',
                right: 'auto',
                top: b.top + 'px',
                bottom: 'auto',
                width: b.width + 'px',
                height: b.height + 'px',
                maxHeight: this.stageHeight + 'px',
            };
        },
        seen: new Set(),
        suppressedHoverKey: null,
        hoverKey: null,
        pendingAction: null,
        clicked: false,
        hoverArea(area, pageId, sceneId) {
            if (this.clicked || globalThis.window?.vsgPlayer?.narrationSpeaking) return;
            const text = String(area.description || '').trim();
            if (!text) {
                this.leaveArea();
                return;
            }
            this.hoveredArea = { x: area.x, y: area.y, width: area.width, height: area.height };
            this.areaPlacement = area.description_position || 'top';
            this.updateHoverBounds();
            const key = JSON.stringify([pageId, sceneId, area.id, text]);
            if (this.suppressedHoverKey === key) return;
            if (this.hoverKey === key && this.visible) return;
            this.$dispatch?.('area-hover-start');
            this.hoveredDescriptionArea = area;
            const instant = this.seen.has(key);
            this.hoverKey = key;
            this.signature = null;
            this.play(text, area.description_position || 'top', key);
            this.seen.add(key);
            if (instant || area.animate_hover_text !== true) this.reveal();
        },
        scheduleHide() {
            clearTimeout(this.hideTimer);
            const player = globalThis.window?.vsgPlayer;
            if (player?.readDescriptions && this.hoveredDescriptionArea)
                player.readDescriptions[player.pickupKey(this.hoveredDescriptionArea)] = true;
            if (this.clicked) {
                const action = this.pendingAction;
                this.pendingAction = null;
                this.clicked = false;
                this.suppressedHoverKey = this.hoverKey;
                this.dismiss();
                action?.();
            } else animatedDescription().scheduleHide.call(this);
        },
        dismiss() {
            if (this.visible) this.suppressedHoverKey = this.hoverKey;
            animatedDescription().dismiss.call(this);
        },
        dismissClickedText() {
            this.suppressedHoverKey = this.hoverKey;
            this.dismiss();
        },
        leaveArea() {
            if (globalThis.window?.vsgPlayer?.narrationSpeaking) return;
            this.suppressedHoverKey = null;
            if (!this.clicked) {
                this.hoverKey = null;
                this.dismiss();
            }
        },
        clickArea(area, action) {
            if (this.clicked || globalThis.window?.vsgPlayer?.narrationSpeaking) return;
            if (!this.visible) {
                action();
                return;
            }
            this.clicked = true;
            this.pendingAction = area.action === 'examine' ? null : action;
            if (this.count >= this.words.length) this.scheduleHide();
        },
        outsideClick(event) {
            if (globalThis.window?.vsgPlayer?.narrationSpeaking) return;
            if (event.target.closest('.preview-hotspot') || event.target.closest('.hover-description') || !this.visible)
                return;
            this.clicked = true;
            this.pendingAction = null;
            if (this.count >= this.words.length) this.scheduleHide();
        },
        resetHover() {
            this.pendingAction = null;
            this.clicked = false;
            this.hoverKey = null;
            this.suppressedHoverKey = null;
            this.seen.clear();
            this.signature = null;
            this.dismiss();
        },
    };
}

export function areaDescriptionBounds(area, width, height, textHeight, position) {
    const boxWidth = Math.min(width, Math.max(400, (area.width || 0) * width));
    const boxHeight = Math.min(textHeight, height);
    const left = Math.max(0, Math.min((area.x || 0) * width, width - boxWidth));
    const desired =
        position === 'area_top'
            ? (area.y || 0) * height - boxHeight - 8
            : ((area.y || 0) + (area.height || 0)) * height + 8;
    return { left, width: boxWidth, top: Math.max(0, Math.min(desired, height - boxHeight)), height: boxHeight };
}
