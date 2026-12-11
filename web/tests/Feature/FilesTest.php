<?php

namespace Tests\Feature;

use App\Models\MediaFile;
use Database\Factories\FolderFactory;
use Illuminate\Support\Facades\Storage;

class FilesTest extends FeatureTestCase
{
    public function test_index_renders_with_variables(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['name' => 'clip.mp4']);
        $r = $this->actingAs($o)->get(route('files.index'))->assertOk();
        $r->assertViewHasAll(['folder', 'breadcrumbs', 'folders', 'files', 'q', 'usage', 'allowed', 'allFolders']);
        $r->assertSee('clip.mp4');
        $this->assertSame($f->size, $r->viewData('usage')['used']);
        $this->assertSame($o->quota_bytes, $r->viewData('usage')['quota']);
    }

    public function test_create_nested_folder(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('files.folders.store'), ['name' => 'Menus'])->assertRedirect();
        $root = \App\Models\Folder::where('name', 'Menus')->first();
        $this->assertNotNull($root);
        $this->assertNull($root->parent_id);
        $this->actingAs($o)->post(route('files.folders.store'), ['name' => 'Summer', 'parent_id' => $root->id])->assertRedirect();
        $this->assertDatabaseHas('folders', ['name' => 'Summer', 'parent_id' => $root->id, 'account_id' => $o->id]);
        $r = $this->actingAs($o)->get(route('files.index', ['folder' => $root->id]))->assertOk();
        $this->assertSame($root->id, $r->viewData('folder')->id);
        $this->assertCount(1, $r->viewData('folders'));
    }

    public function test_folder_name_is_required(): void
    {
        $this->actingAs($this->owner())->post(route('files.folders.store'), ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_rename_folder(): void
    {
        $o = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $o->id, 'name' => 'Old']);
        $this->actingAs($o)->put(route('files.folders.update', $fo), ['name' => 'New'])->assertRedirect();
        $this->assertSame('New', $fo->fresh()->name);
    }

    public function test_delete_folder_cascades_to_files_tracks_and_disk(): void
    {
        $o = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $o->id]);
        $sub = FolderFactory::new()->create(['account_id' => $o->id, 'parent_id' => $fo->id]);
        $f1 = $this->mediaFile($o, ['folder_id' => $fo->id]);
        $f2 = $this->mediaFile($o, ['folder_id' => $sub->id]);
        $keep = $this->mediaFile($o);
        $pl = $this->playlist($o);
        $this->fileTrack($pl, $f1);
        $v = $pl->version;
        $this->actingAs($o)->delete(route('files.destroy-many'), ['folder_ids' => [$fo->id]])->assertRedirect();
        $this->assertDatabaseMissing('folders', ['id' => $fo->id]);
        $this->assertDatabaseMissing('folders', ['id' => $sub->id]);
        $this->assertDatabaseMissing('files', ['id' => $f1->id]);
        $this->assertDatabaseMissing('files', ['id' => $f2->id]);
        $this->assertDatabaseHas('files', ['id' => $keep->id]);
        Storage::disk('media')->assertMissing($f1->path);
        Storage::disk('media')->assertMissing($f2->path);
        Storage::disk('media')->assertExists($keep->path);
        $this->assertSame(0, $pl->tracks()->count());
        $this->assertGreaterThan($v, $pl->fresh()->version, 'affected playlist version bumped');
    }

    public function test_upload_valid_mp4(): void
    {
        $o = $this->owner();
        $r = $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('Promo Video.mp4', $this->mp4Bytes())]);
        $r->assertSuccessful()->assertJsonStructure(['id', 'name', 'kind']);
        $f = MediaFile::find($r->json('id'));
        $this->assertSame('video', $f->kind);
        $this->assertSame($o->id, $f->account_id);
        $this->assertSame(hash('sha256', $this->mp4Bytes()), $f->sha256);
        $this->assertSame(strlen($this->mp4Bytes()), (int) $f->size);
        $this->assertSame($o->id.'/'.$f->uuid, $f->path);
        Storage::disk('media')->assertExists($f->path);
        $this->assertSame(12, $f->duration_sec, 'mvhd duration parsed');
    }

    public function test_upload_valid_png(): void
    {
        $o = $this->owner();
        $r = $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('logo.png', $this->pngBytes())]);
        $r->assertSuccessful();
        $f = MediaFile::find($r->json('id'));
        $this->assertSame('image', $f->kind);
        $this->assertNull($f->duration_sec);
    }

    public function test_upload_valid_zip_with_index_html(): void
    {
        $o = $this->owner();
        $r = $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('site.zip', $this->zipBytes(true))]);
        $r->assertSuccessful();
        $this->assertSame('web', MediaFile::find($r->json('id'))->kind);
    }

    public function test_upload_zip_without_index_html_is_rejected(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('site.zip', $this->zipBytes(false))])->assertStatus(422);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_upload_into_folder(): void
    {
        $o = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $o->id]);
        $r = $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('a.png', $this->pngBytes()), 'folder_id' => $fo->id])->assertSuccessful();
        $this->assertSame($fo->id, MediaFile::find($r->json('id'))->folder_id);
    }

    public function test_upload_rejects_txt(): void
    {
        $r = $this->actingAs($this->owner())->postJson(route('files.upload'), ['file' => $this->upload('notes.txt', 'hello world')]);
        $r->assertStatus(422)->assertJsonStructure(['message', 'errors']);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_upload_rejects_executable_renamed_to_mp4(): void
    {
        $exe = "MZ\x90\x00\x03\x00\x00\x00".str_repeat("\0", 200);
        $this->actingAs($this->owner())->postJson(route('files.upload'), ['file' => $this->upload('evil.mp4', $exe)])->assertStatus(422);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_upload_rejects_php_renamed_to_png(): void
    {
        $this->actingAs($this->owner())->postJson(route('files.upload'), ['file' => $this->upload('shell.png', '<?php system($_GET["c"]); ?>')])->assertStatus(422);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_upload_requires_file(): void
    {
        $this->actingAs($this->owner())->postJson(route('files.upload'), [])->assertStatus(422);
    }

    public function test_upload_over_quota_is_422(): void
    {
        $o = $this->owner(['quota_bytes' => 100]);
        $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('a.png', $this->pngBytes().str_repeat("\0", 200))])->assertStatus(422);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_quota_counts_existing_files(): void
    {
        $o = $this->owner(['quota_bytes' => strlen($this->mp4Bytes()) + 10]);
        $this->mediaFile($o);
        $this->actingAs($o)->postJson(route('files.upload'), ['file' => $this->upload('b.png', $this->pngBytes())])->assertStatus(422);
    }

    public function test_sub_user_upload_counts_to_owner_quota_and_account(): void
    {
        $o = $this->owner();
        $s = $this->subUser($o, ['files.manage']);
        $r = $this->actingAs($s)->postJson(route('files.upload'), ['file' => $this->upload('a.png', $this->pngBytes())])->assertSuccessful();
        $this->assertSame($o->id, MediaFile::find($r->json('id'))->account_id);
    }

    public function test_rename_file(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['name' => 'old.mp4']);
        $this->actingAs($o)->put(route('files.update', $f), ['name' => 'new.mp4'])->assertRedirect();
        $this->assertSame('new.mp4', $f->fresh()->name);
    }

    public function test_move_file_to_folder_and_to_root(): void
    {
        $o = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $o->id]);
        $f = $this->mediaFile($o);
        $this->actingAs($o)->put(route('files.update', $f), ['name' => $f->name, 'folder_id' => $fo->id])->assertRedirect();
        $this->assertSame($fo->id, $f->fresh()->folder_id);
        $this->actingAs($o)->put(route('files.update', $f), ['name' => $f->name, 'folder_id' => null])->assertRedirect();
        $this->assertNull($f->fresh()->folder_id);
    }

    public function test_cannot_move_file_to_foreign_folder(): void
    {
        $o = $this->owner();
        $other = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $other->id]);
        $f = $this->mediaFile($o);
        $this->actingAs($o)->put(route('files.update', $f), ['name' => $f->name, 'folder_id' => $fo->id]);
        $this->assertNull($f->fresh()->folder_id);
    }

    public function test_bulk_delete_removes_disk_file_and_tracks(): void
    {
        $o = $this->owner();
        $f1 = $this->mediaFile($o);
        $f2 = $this->mediaFile($o);
        $pl = $this->playlist($o);
        $this->fileTrack($pl, $f1);
        $this->urlTrack($pl, ['position' => 5]);
        $v = $pl->version;
        $this->actingAs($o)->delete(route('files.destroy-many'), ['ids' => [$f1->id, $f2->id]])->assertRedirect();
        $this->assertDatabaseCount('files', 0);
        Storage::disk('media')->assertMissing($f1->path);
        Storage::disk('media')->assertMissing($f2->path);
        $this->assertSame(1, $pl->tracks()->count());
        $this->assertGreaterThan($v, $pl->fresh()->version);
    }

    public function test_deleting_file_of_playing_broadcast_bumps_broadcast_version(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing']);
        $v = $s['b']->version;
        $this->actingAs($s['owner'])->delete(route('files.destroy-many'), ['ids' => [$s['file']->id]]);
        $this->assertGreaterThan($v, $s['b']->fresh()->version);
        $this->assertSame(2, \App\Models\DeviceTask::where('action', 'update')->count());
    }

    public function test_search_filters_files(): void
    {
        $o = $this->owner();
        $this->mediaFile($o, ['name' => 'summer-menu.mp4']);
        $this->mediaFile($o, ['name' => 'winter.mp4']);
        $r = $this->actingAs($o)->get(route('files.index', ['q' => 'summer']))->assertOk();
        $this->assertSame('summer', $r->viewData('q'));
        $this->assertCount(1, $r->viewData('files'));
        $r->assertSee('summer-menu.mp4')->assertDontSee('winter.mp4');
    }

    public function test_download_returns_bytes(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['name' => 'dl.mp4']);
        $r = $this->actingAs($o)->get(route('files.download', $f))->assertOk();
        $this->assertSame($this->mp4Bytes(), $r->streamedContent() ?: $r->getContent());
    }

    public function test_preview_is_inline(): void
    {
        $o = $this->owner();
        $f = $this->mediaFile($o, ['name' => 'p.png', 'kind' => 'image', 'extension' => 'png', 'mime' => 'image/png'], $this->pngBytes());
        $r = $this->actingAs($o)->get(route('files.preview', $f))->assertOk();
        $this->assertStringNotContainsString('attachment', (string) $r->headers->get('Content-Disposition'));
    }

    public function test_picker_json_shape(): void
    {
        $o = $this->owner();
        $fo = FolderFactory::new()->create(['account_id' => $o->id, 'name' => 'Sub']);
        $f = $this->mediaFile($o, ['name' => 'root.mp4']);
        $inner = $this->mediaFile($o, ['name' => 'inner.mp4', 'folder_id' => $fo->id]);
        $r = $this->actingAs($o)->getJson(route('files.picker'))->assertOk()
            ->assertJsonStructure(['folder', 'breadcrumbs', 'folders' => [['id', 'name']], 'files' => [['id', 'name', 'kind', 'size', 'duration_sec']]]);
        $this->assertSame([$f->id], collect($r->json('files'))->pluck('id')->all());
        $this->assertSame('Sub', $r->json('folders.0.name'));
        $r2 = $this->actingAs($o)->getJson(route('files.picker', ['folder' => $fo->id]))->assertOk();
        $this->assertSame([$inner->id], collect($r2->json('files'))->pluck('id')->all());
        $this->assertNotEmpty($r2->json('breadcrumbs'));
    }

    public function test_deleting_files_scopes_to_ids_only(): void
    {
        $o = $this->owner();
        $a = $this->mediaFile($o);
        $b = $this->mediaFile($o);
        $this->actingAs($o)->delete(route('files.destroy-many'), ['ids' => [$a->id]]);
        $this->assertDatabaseHas('files', ['id' => $b->id]);
        $this->assertDatabaseMissing('files', ['id' => $a->id]);
    }
}
