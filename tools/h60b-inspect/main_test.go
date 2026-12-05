package main

import (
	"reflect"
	"testing"
)

func TestParseDimensions(t *testing.T) {
	cases := []struct{ info string; want []uint64 }{
		{"Dataset: rr\\n  Datatype: int16\\n  Layout: Chunked\\n  Dimensions: [3712 3712]\\n", []uint64{3712,3712}},
		{"Dataset: integer (size=2 bytes), Dataspace: SIMPLE, dims=[3712 3712], Layout: CHUNKED", []uint64{3712,3712}},
		{"Dataset: integer (size=2 bytes), Dataspace: SIMPLE, dims=(3712, 3712), Layout: CHUNKED", []uint64{3712,3712}},
		{"Dataset: integer (size=2 bytes), 2D array [3712 x 3712], chunked (chunks=[256 256 2])", []uint64{3712,3712}},
		{"Dataset: float (size=4 bytes), 1D array [3712], contiguous (address=0x800, size=14848)", []uint64{3712}},
	}
	for _, test := range cases {
		got, err := parseDimensions(test.info)
		if err != nil { t.Fatal(err) }
		if !reflect.DeepEqual(got, test.want) { t.Fatalf("got %v, want %v for %q", got, test.want, test.info) }
	}
}

func TestNumericValuesPreservesSignedInt16(t *testing.T) {
	got, err := numericValues([]int16{-99, 0, 10, 340})
	if err != nil { t.Fatal(err) }
	want := []float64{-99, 0, 10, 340}
	if !reflect.DeepEqual(got, want) { t.Fatalf("got %v, want %v", got, want) }
}

func TestSameDimensions(t *testing.T) {
	if !sameDimensions([]uint64{3712, 3712}, []uint64{3712, 3712}) {
		t.Fatal("identical dimensions reported as different")
	}
	if sameDimensions([]uint64{3712, 3712}, []uint64{3712, 3711}) {
		t.Fatal("different dimensions reported as identical")
	}
}

func TestParseNumericAttributeScalarAndArrayFormats(t *testing.T) {
	cases := map[string]float64{
		"0.1": 0.1,
		"[0.1]": 0.1,
		"[-99]": -99,
		"[ 1.25e-2 ]": 0.0125,
	}
	for input, want := range cases {
		got, ok := parseNumericAttribute(input)
		if !ok || got != want {
			t.Errorf("parseNumericAttribute(%q) = %v, %v; want %v, true", input, got, ok, want)
		}
	}
	if _, ok := parseNumericAttribute("not numeric"); ok {
		t.Fatal("non-numeric attribute unexpectedly parsed")
	}
}

func TestNumericValuesDoesNotCopyFloat64Data(t *testing.T) {
	input := []float64{-99, 0, 0.1, 34}
	got, err := numericValues(input)
	if err != nil { t.Fatal(err) }
	if len(got) == 0 || &got[0] != &input[0] {
		t.Fatal("float64 dataset was copied instead of reused")
	}
}

func TestForEachNumericValueStreamsSignedValues(t *testing.T) {
	input := []int16{-99, 0, 10, 340}
	var got []float64
	if err := forEachNumericValue(input, func(v float64) { got = append(got, v) }); err != nil {
		t.Fatal(err)
	}
	want := []float64{-99, 0, 10, 340}
	if !reflect.DeepEqual(got, want) { t.Fatalf("got %v, want %v", got, want) }
}

func TestNumericInt16ValuesSupportsQualityByteTypes(t *testing.T) {
	for _, input := range []any{[]int8{-99,0,100}, []uint8{0,50,100}} {
		if _,err:=numericInt16Values(input); err!=nil { t.Fatalf("%T: %v",input,err) }
	}
	if _,err:=numericInt16Values([]uint16{0,40000}); err==nil { t.Fatal("out-of-range uint16 unexpectedly accepted") }
}

func TestNumericInt16ValuesAcceptsIntegralFloatReadResults(t *testing.T) {
	got,err:=numericInt16Values([]float64{-99,0,100})
	if err!=nil { t.Fatal(err) }
	want:=[]int16{-99,0,100}
	if !reflect.DeepEqual(got,want) { t.Fatalf("got %v, want %v",got,want) }
	if _,err:=numericInt16Values([]float64{0,1.5}); err==nil { t.Fatal("non-integral float accepted as integer grid") }
}
