package main

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"time"
)

type H60BFrameManifest struct {
	SchemaVersion int `json:"schema_version"`
	Product string `json:"product"`
	ObservationTimeUTC string `json:"observation_time_utc,omitempty"`
	TileSetComplete bool `json:"tile_set_complete"`
	SourceGridWidth int `json:"source_grid_width"`
	SourceGridHeight int `json:"source_grid_height"`
	SourceWindow struct {
		ColumnStart int `json:"column_start"`
		RowStart int `json:"row_start"`
		Width int `json:"width"`
		Height int `json:"height"`
	} `json:"source_window"`
	ScaleFactor float64 `json:"scale_factor"`
	AddOffset float64 `json:"add_offset"`
	MissingRainfall int16 `json:"missing_rainfall"`
	MissingQuality int16 `json:"missing_quality"`
	MinimumQuality int16 `json:"minimum_quality"`
	Bounds geographicBounds `json:"bounds"`
	MinZoom int `json:"min_zoom"`
	MaxZoom int `json:"max_zoom"`
	TileCount int `json:"tile_count"`
	TilePaths []string `json:"tile_paths"`
}

func writeH60BFrameManifest(grid *H60BGrid,bounds geographicBounds,minZoom,maxZoom int,minQuality int16,tilePaths []string,outDir string) error {
	if grid==nil { return fmt.Errorf("H60B grid is nil") }
	m:=H60BFrameManifest{SchemaVersion:1,Product:"H60B",TileSetComplete:true,
		SourceGridWidth:grid.FullWidth,SourceGridHeight:grid.FullHeight,
		ScaleFactor:grid.Scale,AddOffset:grid.Offset,MissingRainfall:grid.MissingRR,
		MissingQuality:grid.MissingQind,MinimumQuality:minQuality,Bounds:bounds,
		MinZoom:minZoom,MaxZoom:maxZoom,TileCount:len(tilePaths),TilePaths:tilePaths}
	if !grid.TimestampUTC.IsZero() { m.ObservationTimeUTC=grid.TimestampUTC.UTC().Format(time.RFC3339) }
	m.SourceWindow.ColumnStart=grid.SourceColStart
	m.SourceWindow.RowStart=grid.SourceRowStart
	m.SourceWindow.Width=grid.Width
	m.SourceWindow.Height=grid.Height
	data,err:=json.MarshalIndent(m,"","  ")
	if err!=nil{return err}
	if err:=os.MkdirAll(outDir,0755);err!=nil{return err}
	tmp:=filepath.Join(outDir,"frame-manifest.json.tmp")
	final:=filepath.Join(outDir,"frame-manifest.json")
	if err:=os.WriteFile(tmp,data,0644);err!=nil{return err}
	if err:=os.Rename(tmp,final);err!=nil{_ = os.Remove(tmp);return err}
	return nil
}

func invalidateH60BFrameManifest(outDir string) error {
	err:=os.Remove(filepath.Join(outDir,"frame-manifest.json"))
	if os.IsNotExist(err) { return nil }
	return err
}
