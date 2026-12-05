package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestWriteH60BFrameManifestMarksCompleteOnlyAfterTiles(t *testing.T) {
	dir:=t.TempDir()
	grid:=&H60BGrid{
		Width:120,Height:80,FullWidth:3712,FullHeight:3712,
		SourceColStart:400,SourceRowStart:900,
		Scale:0.1,Offset:0,MissingRR:-99,MissingQind:-99,
		TimestampUTC:time.Date(2026,12,5,0,0,0,0,time.UTC),
	}
	bounds:=geographicBounds{West:11.8,South:-42,East:44,North:-24}
	paths:=[]string{"2/2/2.png","3/4/4.png"}
	if err:=writeH60BFrameManifest(grid,bounds,2,3,0,paths,dir);err!=nil{t.Fatal(err)}
	data,err:=os.ReadFile(filepath.Join(dir,"frame-manifest.json"));if err!=nil{t.Fatal(err)}
	var got H60BFrameManifest
	if err:=json.Unmarshal(data,&got);err!=nil{t.Fatal(err)}
	if !got.TileSetComplete || got.TileCount!=2 || len(got.TilePaths)!=2 {t.Fatalf("unexpected completion manifest: %+v",got)}
	if got.ObservationTimeUTC!="2026-12-05T00:00:00Z" {t.Fatalf("unexpected observation timestamp %q",got.ObservationTimeUTC)}
	if got.Bounds.West!=11.8 || got.Bounds.North!=-24 {t.Fatalf("unexpected bounds: %+v",got.Bounds)}
	if got.SourceWindow.ColumnStart!=400 || got.SourceWindow.RowStart!=900 || got.SourceWindow.Width!=120 || got.SourceWindow.Height!=80 {t.Fatalf("unexpected source window: %+v",got.SourceWindow)}
}

func TestInvalidateH60BFrameManifestRemovesStaleCompletionMarker(t *testing.T) {
	dir:=t.TempDir()
	path:=filepath.Join(dir,"frame-manifest.json")
	if err:=os.WriteFile(path,[]byte("{\"tile_set_complete\":true}"),0644);err!=nil{t.Fatal(err)}
	if err:=invalidateH60BFrameManifest(dir);err!=nil{t.Fatal(err)}
	if _,err:=os.Stat(path);!os.IsNotExist(err){t.Fatalf("stale manifest still exists or stat failed: %v",err)}
	if err:=invalidateH60BFrameManifest(dir);err!=nil{t.Fatalf("missing manifest should be harmless: %v",err)}
}
