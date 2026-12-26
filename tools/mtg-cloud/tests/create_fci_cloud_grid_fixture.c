#include <netcdf.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define GRID 5568
#define CELLS ((size_t)GRID * (size_t)GRID)

static void check(int status, const char *operation) {
    if (status != NC_NOERR) {
        fprintf(stderr, "%s: %s\n", operation, nc_strerror(status));
        exit(1);
    }
}
static void add_member(int ncid, nc_type type, const char *name, int8_t value) {
    check(nc_insert_enum(ncid, type, name, &value), "insert enum member");
}
static void put_text(int ncid, int varid, const char *name, const char *value) {
    check(nc_put_att_text(ncid, varid, name, strlen(value), value), name);
}

int main(int argc, char **argv) {
    if (argc != 2) {
        fprintf(stderr, "Usage: create_fci_cloud_grid_fixture <output.nc>\n");
        return 2;
    }
    int ncid = -1, xdim = -1, ydim = -1;
    int cloud_var = -1, quality_var = -1, x_var = -1, y_var = -1, projection_var = -1;
    nc_type cloud_type = NC_NAT, quality_type = NC_NAT;
    check(nc_create(argv[1], NC_NETCDF4 | NC_CLOBBER, &ncid), "create fixture");
    check(nc_def_dim(ncid, "number_of_rows", GRID, &ydim), "define rows");
    check(nc_def_dim(ncid, "number_of_columns", GRID, &xdim), "define columns");

    check(nc_def_enum(ncid, NC_BYTE, "cloud_mask", &cloud_type), "define cloud enum");
    add_member(ncid, cloud_type, "Not processed (no or corrupt data)", 0);
    add_member(ncid, cloud_type, "Cloud free (no cloud, snow or ice)", 1);
    add_member(ncid, cloud_type, "Cloud contaminated (partial or semitransparent cloud)", 2);
    add_member(ncid, cloud_type, "Cloud filled (opaque cloud filled)", 3);
    add_member(ncid, cloud_type, "Dust contaminated", 4);
    add_member(ncid, cloud_type, "Dust filled (opaque)", 5);
    add_member(ncid, cloud_type, "Ash contaminated", 6);
    add_member(ncid, cloud_type, "Ash filled (opaque)", 7);
    add_member(ncid, cloud_type, "Snow or ice contaminated", 8);
    add_member(ncid, cloud_type, "Undefined", 9);

    check(nc_def_enum(ncid, NC_BYTE, "quality_overall_processing_type", &quality_type), "define quality enum");
    add_member(ncid, quality_type, "Not processed (no or corrupt data)", 0);
    add_member(ncid, quality_type, "Good quality (high confidence)", 1);
    add_member(ncid, quality_type, "Poor quality (low confidence - reclassified after restoral tests)", 2);
    add_member(ncid, quality_type, "Poor quality (low confidence - sunlight)", 3);

    int dims[2] = {ydim, xdim};
    check(nc_def_var(ncid, "cloud_state", cloud_type, 2, dims, &cloud_var), "define cloud_state");
    check(nc_def_var(ncid, "quality_overall_processing", quality_type, 2, dims, &quality_var), "define quality");
    check(nc_def_var(ncid, "x", NC_SHORT, 1, &xdim, &x_var), "define x");
    check(nc_def_var(ncid, "y", NC_SHORT, 1, &ydim, &y_var), "define y");
    check(nc_def_var(ncid, "mtg_geos_projection", NC_INT, 0, NULL, &projection_var), "define projection");
    check(nc_def_var_deflate(ncid, cloud_var, 0, 1, 1), "compress cloud mask");
    check(nc_def_var_deflate(ncid, quality_var, 0, 1, 1), "compress quality mask");

    put_text(ncid, cloud_var, "long_name", "Cloud Mask");
    put_text(ncid, cloud_var, "grid_mapping", "mtg_geos_projection");
    put_text(ncid, cloud_var, "coordinates", "x y");
    put_text(ncid, quality_var, "long_name", "Overall processing quality");
    put_text(ncid, quality_var, "grid_mapping", "mtg_geos_projection");
    put_text(ncid, quality_var, "coordinates", "x y");

    put_text(ncid, x_var, "long_name", "2km x coordinate in mtg_geos_projection for each data point");
    put_text(ncid, x_var, "standard_name", "projection_x_coordinate");
    put_text(ncid, x_var, "axis", "X");
    put_text(ncid, x_var, "units", "1");
    check(nc_put_att_double(ncid, x_var, "scale_factor", NC_DOUBLE, 1, (double[]){-5.58877763979e-05}), "x scale");
    check(nc_put_att_double(ncid, x_var, "add_offset", NC_DOUBLE, 1, (double[]){0.155619516969}), "x offset");
    short range[2] = {1, GRID};
    check(nc_put_att_short(ncid, x_var, "valid_range", NC_SHORT, 2, range), "x range");

    put_text(ncid, y_var, "long_name", "2km y coordinate in mtg_geos_projection for each data point");
    put_text(ncid, y_var, "standard_name", "projection_y_coordinate");
    put_text(ncid, y_var, "axis", "Y");
    put_text(ncid, y_var, "units", "1");
    check(nc_put_att_double(ncid, y_var, "scale_factor", NC_DOUBLE, 1, (double[]){5.58877763979e-05}), "y scale");
    check(nc_put_att_double(ncid, y_var, "add_offset", NC_DOUBLE, 1, (double[]){-0.155619516969}), "y offset");
    check(nc_put_att_short(ncid, y_var, "valid_range", NC_SHORT, 2, range), "y range");

    put_text(ncid, projection_var, "long_name", "MTG geostationary projection");
    put_text(ncid, projection_var, "grid_mapping_name", "geostationary");
    check(nc_put_att_double(ncid, projection_var, "perspective_point_height", NC_DOUBLE, 1, (double[]){35786400.0}), "projection height");
    check(nc_put_att_double(ncid, projection_var, "semi_major_axis", NC_DOUBLE, 1, (double[]){6378137.0}), "projection major axis");
    check(nc_put_att_double(ncid, projection_var, "semi_minor_axis", NC_DOUBLE, 1, (double[]){6356752.0}), "projection minor axis");
    check(nc_put_att_double(ncid, projection_var, "longitude_of_projection_origin", NC_DOUBLE, 1, (double[]){0.0}), "projection longitude");
    put_text(ncid, projection_var, "sweep_angle_axis", "y");

    put_text(ncid, NC_GLOBAL, "platform", "MTI1");
    put_text(ncid, NC_GLOBAL, "product_id", "FCI2CLMFDHSI");
    put_text(ncid, NC_GLOBAL, "time_coverage_start", "20261226101000");
    put_text(ncid, NC_GLOBAL, "time_coverage_end", "20261226102120");
    check(nc_enddef(ncid), "end define mode");

    int16_t *x_values = (int16_t *)malloc(GRID * sizeof(int16_t));
    int16_t *y_values = (int16_t *)malloc(GRID * sizeof(int16_t));
    int8_t *cloud_values = (int8_t *)malloc(CELLS);
    int8_t *quality_values = (int8_t *)malloc(CELLS);
    if (!x_values || !y_values || !cloud_values || !quality_values) {
        fprintf(stderr, "fixture allocation failed\n");
        return 1;
    }
    for (int i = 0; i < GRID; i++) {
        x_values[i] = (int16_t)(i + 1);
        y_values[i] = (int16_t)(i + 1);
    }
    for (size_t i = 0; i < CELLS; i++) {
        cloud_values[i] = (int8_t)((i % 3) + 1);
        quality_values[i] = 1;
    }
    int projection_value = 0;
    check(nc_put_var_short(ncid, x_var, x_values), "write x");
    check(nc_put_var_short(ncid, y_var, y_values), "write y");
    check(nc_put_var(ncid, cloud_var, cloud_values), "write cloud_state");
    check(nc_put_var(ncid, quality_var, quality_values), "write quality");
    check(nc_put_var_int(ncid, projection_var, &projection_value), "write projection");
    check(nc_close(ncid), "close fixture");
    free(x_values); free(y_values); free(cloud_values); free(quality_values);
    return 0;
}
