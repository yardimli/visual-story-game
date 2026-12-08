// Dialog scenes share normal scene navigation, backgrounds and audio channels.
export function dialogScenes() {
    return {
        dialogScenePeople() {
            const scene = this.displayed;
            if (scene?.scene_type !== 'dialog') return [];
            const overrides = this.dialogFrame()?.scene_people || [];
            return (scene.hotspots || [])
                .map((person) => {
                    const override = overrides.find((row) => row.area_id === person.id);
                    const bounds = override || person.overlay_bounds || person;
                    const image = this.asset(override?.asset_id || person.overlay_asset_id);
                    return {
                        id: person.id,
                        name: person.label,
                        url: image?.url,
                        style: `left:${bounds.x * 100}%;top:${bounds.y * 100}%;width:${bounds.width * 100}%;height:${bounds.height * 100}%`,
                    };
                })
                .filter((person) => person.url);
        },
        dialogIndex: -1,
        dialogHeld: false,
        dialogVersion: 0,
        dialogTimer: null,
        dialogFrame() {
            return this.displayed?.scene_type === 'dialog' ? this.displayed.dialog_frames?.[this.dialogIndex] : null;
        },
        dialogKey() {
            return `${this.previewPageId}:${this.previewId}:dialog:${this.dialogVersion}`;
        },
        dialogSpeaker() {
            const character = this.characters?.find((c) => c.id === this.dialogFrame()?.character_id);
            return (
                (this.displayed?.dialog_layout?.name_format === 'full_name' ? character?.full_name?.trim() : '') ||
                character?.name ||
                'Character'
            );
        },
        dialogNamePosition() {
            return this.displayed?.dialog_layout?.name_position || 'inside';
        },
        dialogPortraitPosition() {
            const layout = this.displayed?.dialog_layout;
            const position = layout?.portrait_position || 'left';
            return position === 'characters'
                ? layout.characters?.find((row) => row.character_id === this.dialogFrame()?.character_id)?.position ||
                      'left'
                : position;
        },
        cancelDialogScene() {
            clearTimeout(this.dialogTimer);
            this.dialogVersion++;
            this.dialogIndex = -1;
            this.dialogHeld = false;
        },
        beginDialogScene() {
            this.cancelDialogScene();
            const key = this.dialogKey();
            const start = () => {
                if (key !== this.dialogKey() || !this.preview) return;
                if (this.sceneTransition || this.introVideo) this.dialogTimer = setTimeout(start, 50);
                else this.nextDialogFrame();
            };
            start();
        },
        nextDialogFrame() {
            clearTimeout(this.dialogTimer);
            this.dialogHeld = false;
            this.dialogVersion++;
            this.dialogIndex++;
            const frame = this.dialogFrame();
            if (!frame) {
                this.soundPlayer?.channel('voice', null);
                const scenes = this.previewPages.find((p) => p.id === this.previewPageId);
                const list = (
                    this.previewPageId === this.editorPageId ? this.document.visuals : scenes?.visuals || []
                ).filter((v) => v.kind === 'scene');
                const next = list[list.findIndex((v) => v.id === this.previewId) + 1];
                if (next) this.transitionScene(next.id, this.previewPageId);
                else this.nextPreviewPage();
                return;
            }
            if (frame.sound_id)
                this.soundPlayer?.channel(
                    'voice',
                    this.audioSounds.find((s) => s.id === Number(frame.sound_id)),
                );
            else this.soundPlayer?.speak(frame.text, this.audioSounds);
            if (!frame.text?.trim()) this.dialogFrameCompleted(this.dialogKey());
        },
        holdDialogFrame() {
            this.dialogHeld = true;
            clearTimeout(this.dialogTimer);
            this.stopNarration();
        },
        dialogFrameCompleted(key) {
            if (key !== this.dialogKey() || this.dialogHeld || !this.dialogFrame()) return;
            clearTimeout(this.dialogTimer);
            const advance = () => {
                if (
                    key !== this.dialogKey() ||
                    this.dialogHeld ||
                    !this.preview ||
                    this.sceneTransition ||
                    this.introVideo
                )
                    return;
                if (this.narrationSpeaking) this.dialogTimer = setTimeout(advance, 50);
                else this.nextDialogFrame();
            };
            this.dialogTimer = setTimeout(advance, 350);
        },
    };
}
